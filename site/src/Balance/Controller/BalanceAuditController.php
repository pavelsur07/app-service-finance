<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Infrastructure\Query\BalanceHistoryQuery;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class BalanceAuditController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
        private readonly BalanceHistoryQuery $history,
    ) {
    }

    #[Route('/balance/history/{type}/{id}', name: 'balance_audit', methods: ['GET'])]
    public function __invoke(Request $request, string $type, string $id): Response
    {
        $companyId = $this->activeCompany->getActiveCompany()->getId();
        if (null === $companyId) {
            throw $this->createAccessDeniedException();
        }
        $this->access->actor($companyId);
        $this->history->subject($companyId, $type, $id);
        $page = max(1, $request->query->getInt('page', 1));
        $link = fn (int $number): string => $this->generateUrl('balance_audit', ['type' => $type, 'id' => $id] + array_replace($request->query->all(), ['page' => $number]));

        return $this->render('balance/audit.html.twig', [
            'props' => ['type' => $type, 'id' => $id, 'page' => $page, 'next' => $link($page + 1), 'previous' => $link(max(1, $page - 1))],
            'objectType' => $type, 'objectId' => $id, 'permissions' => $this->access->permissions($companyId), 'book' => $this->query->book($companyId),
        ]);
    }
}
