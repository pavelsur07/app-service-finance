<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Application\DTO\CashTransactionSplitsInput;
use App\Cash\Application\Transaction\SaveCashTransactionSplitsAction;
use App\Cash\Exception\CashTransactionNotFoundException;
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
 * Разбивка операции по статьям, целиком. Текущие строки — в карточке, статьи — в вариантах формы.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions/{id}/splits', name: 'api_cash_transaction_splits', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
final class CashTransactionSplitsApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly SaveCashTransactionSplitsAction $save,
    ) {
    }

    #[OA\Put(summary: 'Заменить разбивку операции по статьям', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashTransactionSplitsInput::class)))]
    #[OA\Response(response: 204, description: 'Сохранено')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки строк в fields (rows[0].amount); domain_rule_violated — суммы не сходятся, статья недоступна или повторяется, документы ОПиУ, перевод, удалённая операция, закрытый период')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] CashTransactionSplitsInput $input): Response
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $tx = $this->transactions->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashTransactionNotFoundException();
        ($this->save)($tx, $input);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
