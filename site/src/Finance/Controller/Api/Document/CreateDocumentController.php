<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\Document;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Request\DocumentFormRequest;
use App\Finance\Application\CreateManualDocumentAction;
use App\Finance\Application\Service\DocumentCopyBuilder;
use App\Finance\Application\Service\DocumentFingerprint;
use App\Finance\Application\Service\FinanceDocumentResponsibilityCenterNormalizer;
use App\Finance\Entity\Document;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Exception\DocumentConflictException;
use App\Finance\Infrastructure\Http\DocumentForm;
use App\Finance\Repository\DocumentRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Создание и сохранение копии. Ключ повтора становится ID документа: повтор тех же данных возвращает
 * тот же документ, другие данные с тем же ключом — 409.
 */
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/documents', name: 'api_finance_documents_create', methods: ['POST'])]
final class CreateDocumentController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DocumentRepository $documents,
        private readonly DocumentCopyBuilder $copy,
        private readonly DocumentForm $form,
        private readonly FinanceDocumentResponsibilityCenterNormalizer $normalizer,
        private readonly CreateManualDocumentAction $create,
    ) {
    }

    #[OA\Post(summary: 'Создать документ ОПиУ', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: DocumentFormRequest::class)))]
    #[OA\Response(response: 201, description: 'Создан (или уже был создан этим ключом)', content: new OA\JsonContent(required: ['id'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 404, description: 'Исходный документ копии не найден')]
    #[OA\Response(response: 409, description: 'document_already_saved — документ с этим ключом записан с другими данными')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields, операции — operations[N].поле; domain_rule_violated — бизнес-правило')]
    public function __invoke(
        #[MapRequestPayload(serializationContext: DocumentFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] DocumentFormRequest $request,
    ): JsonResponse {
        $company = $this->activeCompany->getActiveCompany();
        if (null === $request->idempotencyKey) {
            throw new \DomainException('Нужен ключ повтора.');
        }
        $id = Uuid::fromString($request->idempotencyKey)->toString();
        if (null === $request->sourceId) {
            $document = (new Document($id, $company))->setStatus(DocumentStatus::ACTIVE);
        } else {
            $source = $this->documents->findByIdAndCompany($request->sourceId, (string) $company->getId());
            if (null === $source || $source->isDeleted()) {
                throw $this->createNotFoundException();
            }
            // Статус, архивные контрагент и ЦФО — от оригинала; остальное заменяет запрос.
            $document = $this->copy->build($source, $id);
        }
        $form = $this->form->create($document, $company);
        $errors = $this->form->submit($form, $document, $request);
        if (null !== $errors) {
            return $errors;
        }
        $this->normalizer->prepareNewManualDocument($document, $company);
        $content = DocumentFingerprint::content($document);
        $saved = ($this->create)($document);
        if ($content !== DocumentFingerprint::content($saved)) {
            throw DocumentConflictException::alreadySaved();
        }

        return $this->json(['id' => $saved->getId()], JsonResponse::HTTP_CREATED);
    }
}
