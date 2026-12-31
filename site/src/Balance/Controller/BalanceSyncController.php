<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Application\BalanceSync;
use App\Balance\Application\CashPostingSettings;
use App\Balance\Application\SyncOverview;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Company\Security\ModuleAccess;
use App\MoySklad\Facade\MoySkladFacade;
use App\Shared\Service\ActiveCompanyService;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class BalanceSyncController extends AbstractController
{
    public function __construct(private readonly ActiveCompanyService $active, private readonly BalanceAccess $access, private readonly LedgerQuery $query, private readonly BalanceSync $sync, private readonly SyncOverview $overview, private readonly MoySkladFacade $stores)
    {
    }

    #[Route('/balance/sync', name: 'balance_sync', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $companyId = $this->active->getActiveCompany()->getId() ?? throw $this->createAccessDeniedException();
        $actor = $this->access->actor($companyId, 'manage');
        $today = CashPostingSettings::today();
        $date = $request->query->getString('date', $today);
        LedgerAmount::date($date);
        $readStores = $this->isGranted(ModuleAccess::MARKETPLACE_READ);
        $writeStores = $readStores && $this->isGranted(ModuleAccess::MARKETPLACE_WRITE);
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
            if ($date !== $today || !$this->isCsrfTokenValid('sync_'.$companyId, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $id = $request->request->getString('id');
            $retry = $request->request->getString('retry');
            if ('store' === $retry && !$writeStores) {
                throw $this->createAccessDeniedException();
            }
            $count = match (true) {
                'all' === $retry => $this->sync->retry($companyId, $actor, null),
                'cash' === $retry && Uuid::isValid($id) => $this->sync->retry($companyId, $actor, $id),
                'store' === $retry && Uuid::isValid($id) => (int) $this->stores->retryBalance($companyId, $id),
                default => throw $this->createNotFoundException(),
            };
            $this->addFlash($count ? 'success' : 'warning', $count ? sprintf('В очередь отправлено заданий — %d.', $count) : 'Нет доступных заданий для повтора.');

            return $this->redirectToRoute('balance_sync');
        }

        $summary = $this->overview->forDate($companyId, $date, $readStores);
        $filter = $request->query->getString('status', 'all');
        if (!in_array($filter, ['all', 'error', 'setup', 'queued', 'processing'], true)) {
            throw $this->createNotFoundException();
        }
        $items = $summary['cash']['items'];
        $pager = new Pagerfanta(new ArrayAdapter('all' === $filter ? $items : array_values(array_filter($items, static fn ($item) => $item->status === $filter))));
        $pager->setMaxPerPage(50);
        $pager->setCurrentPage(max(1, min($pager->getNbPages(), $request->query->getInt('page', 1))));

        $context = compact('companyId', 'date', 'today', 'readStores', 'writeStores', 'summary', 'pager', 'filter') + [
            'book' => $this->query->book($companyId), 'permissions' => $this->access->permissions($companyId),
        ];
        if ($request->query->getBoolean('panel')) {
            return $this->json(['html' => $this->renderView('balance/_sync_panel.html.twig', $context)], headers: ['Cache-Control' => 'private, no-store']);
        }

        return $this->render('balance/sync.html.twig', $context + [
            'history' => $this->sync->history($companyId), 'runs' => $readStores ? $this->stores->balanceHistory($companyId) : [],
        ])->setPrivate();
    }
}
