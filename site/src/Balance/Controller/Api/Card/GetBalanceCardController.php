<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Card;

use App\Balance\Api\Response\BalanceCardView;
use App\Balance\Infrastructure\Http\LedgerPeriod;
use App\Balance\Infrastructure\Query\CardQuery;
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
#[Route('/api/balance/accounts/{id}/card', name: 'api_balance_account_card', defaults: ['article' => false], methods: ['GET'])]
#[Route('/api/balance/articles/{id}/card', name: 'api_balance_article_card', defaults: ['article' => true], methods: ['GET'])]
final class GetBalanceCardController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly CardQuery $query,
    ) {
    }

    #[OA\Get(summary: 'Карточка счёта или статьи: остатки, обороты и движения за период', tags: ['Balance'])]
    #[OA\Parameter(name: 'from', in: 'query', description: 'По умолчанию начало текущего месяца по Москве', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'to', in: 'query', description: 'По умолчанию сегодня по Москве', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'search', in: 'query', description: 'Номер («45», «№ 45»), часть основания или название счёта другой стороны', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'direction', in: 'query', schema: new OA\Schema(type: 'string', enum: ['increase', 'decrease']))]
    #[OA\Parameter(name: 'account_id', in: 'query', description: 'Счёт статьи; у карточки счёта не применяется', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', default: 1))]
    #[OA\Response(response: 200, description: 'Карточка', content: new OA\JsonContent(ref: new Model(type: BalanceCardView::class)))]
    #[OA\Response(response: 404, description: 'Счёта или статьи нет в компании')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — неверный период или фильтр')]
    public function __invoke(Request $request, string $id, bool $article): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $manage = $this->access->permissions($companyId)['manage'];
        $query = $request->query;
        $period = LedgerPeriod::fromQuery($query);
        $filters = ['search' => $query->getString('search'), 'direction' => $query->getString('direction'), 'account_id' => $query->getString('account_id')];
        $page = $query->getInt('page', 1);

        return $this->json($article
            ? $this->query->article($companyId, $id, $period, $manage, $filters, $page)
            : $this->query->account($companyId, $id, $period, $manage, $filters, $page));
    }
}
