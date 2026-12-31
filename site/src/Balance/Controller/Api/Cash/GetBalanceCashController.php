<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Cash;

use App\Balance\Api\Response\BalanceCashView;
use App\Balance\Application\CashReview;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/cash', name: 'api_balance_cash', methods: ['GET'])]
final class GetBalanceCashController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly CashReview $review,
    ) {
    }

    #[OA\Get(summary: 'Проводки ДДС: автопроведение и операции без счёта', tags: ['Balance'])]
    #[OA\Parameter(name: 'groups', in: 'query', description: 'Сколько групп вернуть', schema: new OA\Schema(type: 'integer', default: 50))]
    #[OA\Response(response: 200, description: 'Состояние и группы', content: new OA\JsonContent(ref: new Model(type: BalanceCashView::class)))]
    #[OA\Response(response: 403, description: 'Нужно право manage')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return $this->json($this->review->view($companyId, $actor, $request->query->getInt('groups', CashReview::GROUPS)));
    }
}
