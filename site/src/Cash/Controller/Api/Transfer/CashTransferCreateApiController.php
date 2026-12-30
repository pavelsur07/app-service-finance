<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transfer;

use App\Cash\Api\Request\CashTransferFormRequest;
use App\Cash\Application\DTO\CashTransferFormData;
use App\Cash\Application\DTO\CreateCashTransferCommand;
use App\Cash\Application\Transfer\CreateCashTransferByKeyAction;
use App\Cash\Http\CashAutoRulePage;
use App\Cash\Http\CashTransferPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Создание перевода: повтор тех же данных с тем же ключом возвращает тот же перевод, другие данные — 409. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transfers', name: 'api_cash_transfer_create', methods: ['POST'])]
final class CashTransferCreateApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransferPage $page,
        private readonly CreateCashTransferByKeyAction $create,
    ) {
    }

    #[OA\Post(summary: 'Создать перевод', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashTransferFormRequest::class)))]
    #[OA\Response(response: 201, description: 'Создан (или уже был создан этим ключом)', content: new OA\JsonContent(required: ['id'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 409, description: 'cash_transfer_already_saved — перевод с этим ключом записан с другими данными или удалён')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields (occurredAt, sourceAccount, sourceAmount, targetAccount, targetAmount, description, idempotencyKey); domain_rule_violated — нет ключа повтора, счета, суммы, валюты, закрытый период')]
    public function __invoke(
        #[MapRequestPayload(serializationContext: CashTransferFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] CashTransferFormRequest $request,
    ): JsonResponse {
        if (null === $request->idempotencyKey) {
            throw new \DomainException('Нужен ключ повтора.');
        }
        $company = $this->companyService->getActiveCompany();
        $data = new CashTransferFormData(strtolower($request->idempotencyKey));
        $form = $this->page->form($company, $data);
        $form->submit($request->formData());
        if (!$form->isValid()) {
            return CashAutoRulePage::formErrorResponse($form);
        }

        return $this->json(['id' => ($this->create)(new CreateCashTransferCommand(
            (string) $company->getId(),
            (string) $data->sourceAccount?->getId(),
            (string) $data->targetAccount?->getId(),
            $data->normalizedSourceAmount(),
            $data->normalizedTargetAmount(),
            $data->requiredOccurredAt(),
            $data->idempotencyKey,
            $data->description,
        ))->transferId], JsonResponse::HTTP_CREATED);
    }
}
