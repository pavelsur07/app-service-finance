<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Accrual;

use App\Balance\Api\Response\BalanceAccrualPosting;
use App\Balance\Api\Response\BalanceJournalLink;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/accruals/documents/{id}', name: 'api_balance_accrual_posting', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class GetBalanceAccrualPostingController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
    ) {
    }

    #[OA\Get(summary: 'Документ Баланса по документу ОПиУ', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Состояние; у документа без начисления все поля пусты', content: new OA\JsonContent(ref: new Model(type: BalanceAccrualPosting::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к Балансу')]
    public function __invoke(string $id): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $this->access->actor($companyId);
        $state = $this->query->accrualState($companyId, $id);

        return $this->json(new BalanceAccrualPosting(
            null === ($state['document_id'] ?? null) ? null : new BalanceJournalLink($state['document_id'], (string) $state['number']),
            null !== ($state['due'] ?? null),
            $state['failure'] ?? null,
        ));
    }
}
