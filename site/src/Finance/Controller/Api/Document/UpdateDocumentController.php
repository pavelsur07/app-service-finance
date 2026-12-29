<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\Document;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Request\DocumentFormRequest;
use App\Finance\Application\Service\DocumentFingerprint;
use App\Finance\Application\Service\FinanceDocumentResponsibilityCenterNormalizer;
use App\Finance\Application\UpdateManualDocumentAction;
use App\Finance\Exception\DocumentConflictException;
use App\Finance\Infrastructure\Http\DocumentForm;
use App\Finance\Repository\DocumentRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Правка документа целиком: сохранённая операция, которой нет в запросе, удаляется. Статус и основание не меняются. */
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/documents/{id}', name: 'api_finance_documents_update', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
final class UpdateDocumentController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DocumentRepository $documents,
        private readonly DocumentForm $form,
        private readonly FinanceDocumentResponsibilityCenterNormalizer $normalizer,
        private readonly UpdateManualDocumentAction $update,
    ) {
    }

    #[OA\Put(summary: 'Изменить документ ОПиУ', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: DocumentFormRequest::class)))]
    #[OA\Response(response: 204, description: 'Сохранён')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 404, description: 'Документ не найден или удалён')]
    #[OA\Response(response: 409, description: 'document_changed — документ изменён после открытия')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields, операции — operations[N].поле; domain_rule_violated — превышен остаток операции ДДС, документ сделки или зарплаты, сторно')]
    public function __invoke(
        string $id,
        #[MapRequestPayload(serializationContext: DocumentFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] DocumentFormRequest $request,
    ): Response {
        $company = $this->activeCompany->getActiveCompany();
        $document = $this->documents->findByIdAndCompany($id, (string) $company->getId());
        if (null === $document || $document->isDeleted()) {
            throw $this->createNotFoundException();
        }
        $document->assertNotManagedRevision();
        if ($request->version !== DocumentFingerprint::version($document)) {
            throw DocumentConflictException::changed();
        }

        $status = $document->getStatus();
        $date = $document->getDate()->setTime(0, 0);
        $header = $this->normalizer->snapshotDocument($document);
        $operations = $this->normalizer->snapshotOperations($document);
        $form = $this->form->create($document, $company);
        $errors = $this->form->submit($form, $document, $request);
        if (null !== $errors) {
            return $errors;
        }
        $document->getCashTransaction()?->assertCanAllocateAmount($document->getTotalAmount(), $document);
        $this->normalizer->prepareExistingManualDocument($document, $company, $header, $operations);
        ($this->update)($document, $status, $date);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
