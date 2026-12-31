<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Infrastructure\Http\LedgerPeriod;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class BalanceCardController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
    ) {
    }

    #[Route('/balance/accounts/{id}/card', name: 'balance_account_card', defaults: ['article' => false], methods: ['GET'])]
    #[Route('/balance/articles/{id}/card', name: 'balance_article_card', defaults: ['article' => true], methods: ['GET'])]
    public function __invoke(Request $request, string $id, bool $article): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $this->access->actor($companyId);
        $item = $article ? $this->query->category($companyId, $id) : $this->query->account($companyId, $id);

        return $this->render('balance/card.html.twig', [
            'item' => $item,
            'article' => $article,
            'parent' => $article && null !== $item['parent_id'] ? $this->query->category($companyId, (string) $item['parent_id']) : null,
            'period' => LedgerPeriod::fromQuery($request->query),
            'permissions' => $this->access->permissions($companyId),
            'book' => $this->query->book($companyId),
            'props' => ['kind' => $article ? 'articles' : 'accounts', 'id' => $id],
        ]);
    }
}
