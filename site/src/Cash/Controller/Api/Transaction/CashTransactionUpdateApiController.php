<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashTransactionFormRequest;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Application\Transaction\UpdateCashTransactionAction;
use App\Cash\Exception\CashTransactionNotFoundException;
use App\Cash\Http\CashAutoRulePage;
use App\Cash\Http\CashTransactionForm;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Правка операции целиком: пустые статья, контрагент и описание снимаются, проект и ЦФО остаются прежними.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions/{id}', name: 'api_cash_transaction_update', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
final class CashTransactionUpdateApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly CashTransactionService $service,
        private readonly CashTransactionForm $form,
        private readonly UpdateCashTransactionAction $update,
    ) {
    }

    #[OA\Put(summary: 'Изменить операцию ДДС', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashTransactionFormRequest::class)))]
    #[OA\Response(response: 204, description: 'Сохранена')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields; cash_transaction_multi_split — у операции несколько строк разбивки, сумму и статью менять нельзя; domain_rule_violated — перевод, удалённая операция, закрытый период, пара проекта и ЦФО')]
    public function __invoke(string $id, #[MapRequestPayload(serializationContext: CashTransactionFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] CashTransactionFormRequest $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $tx = $this->transactions->findOneByIdAndCompanyId($id, (string) $company->getId()) ?? throw new CashTransactionNotFoundException();
        $this->service->assertStandaloneTransaction($tx);
        if ($tx->isDeleted()) {
            throw new \DomainException('Операция удалена. Восстановите её, чтобы изменить.');
        }
        // Текущие значения нужны форме: архивные контрагент и ЦФО операции остаются допустимыми.
        $dto = CashTransactionDTO::fromTransaction($tx);
        $form = $this->form->create($company, $dto);
        $form->submit($request->formData());
        if (!$form->isValid()) {
            return CashAutoRulePage::formErrorResponse($form);
        }
        ($this->update)($tx, $dto);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
