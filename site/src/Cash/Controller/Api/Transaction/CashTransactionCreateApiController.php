<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashTransactionFormRequest;
use App\Cash\Application\CreateCashTransactionByKeyAction;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Http\CashAutoRulePage;
use App\Cash\Http\CashTransactionForm;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Создание операции. Ключ повтора становится её ID: повтор тех же данных возвращает ту же операцию,
 * другие данные с тем же ключом — 409.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions', name: 'api_cash_transaction_create', methods: ['POST'])]
final class CashTransactionCreateApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionForm $form,
        private readonly CreateCashTransactionByKeyAction $create,
    ) {
    }

    #[OA\Post(summary: 'Создать операцию ДДС', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashTransactionFormRequest::class)))]
    #[OA\Response(response: 201, description: 'Создана (или уже была создана этим ключом)', content: new OA\JsonContent(required: ['id'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 409, description: 'cash_transaction_already_saved — операция с этим ключом записана с другими данными')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields (имена полей формы: occurredAt, moneyAccount, direction, amount, cashflowCategory, projectDirection, responsibilityCenterId, counterpartyId, idempotencyKey); domain_rule_violated — закрытый период, пара проекта и ЦФО')]
    public function __invoke(
        #[MapRequestPayload(serializationContext: CashTransactionFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] CashTransactionFormRequest $request,
    ): JsonResponse {
        $dto = new CashTransactionDTO();
        $form = $this->form->create($this->companyService->getActiveCompany(), $dto, withKey: true);
        $form->submit($request->formData() + ['idempotencyKey' => $request->idempotencyKey]);
        if (null === $dto->idempotencyKey) {
            $form->get('idempotencyKey')->addError(new FormError('Нужен ключ повтора.'));
        }
        if (!$form->isValid()) {
            return CashAutoRulePage::formErrorResponse($form);
        }
        $dto->idempotencyKey = strtolower((string) $dto->idempotencyKey);

        return $this->json(['id' => ($this->create)($dto)->getId()], JsonResponse::HTTP_CREATED);
    }
}
