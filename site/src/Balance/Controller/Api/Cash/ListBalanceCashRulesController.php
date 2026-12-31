<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Cash;

use App\Balance\Api\Response\BalanceCashRules;
use App\Balance\Application\CashRulesTable;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/cash/rules', name: 'api_balance_cash_rules', methods: ['GET'])]
final class ListBalanceCashRulesController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly CashRulesTable $rules,
    ) {
    }

    #[OA\Get(summary: 'Правила проводок ДДС', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Правила и счета для выбора', content: new OA\JsonContent(ref: new Model(type: BalanceCashRules::class)))]
    #[OA\Response(response: 403, description: 'Нужно право manage')]
    public function __invoke(): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return $this->json($this->rules->view($companyId));
    }
}
