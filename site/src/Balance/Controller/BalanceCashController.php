<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Application\CashPostingSettings;
use App\Balance\Application\CashReconciliation;
use App\Balance\Application\ProcessCashPostingAction;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Facade\BalanceFacade;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Cash\Facade\CashFacade;
use App\Company\Facade\CounterpartyFacade;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class BalanceCashController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $active,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
        private readonly BalanceFacade $balance,
        private readonly CashFacade $cash,
        private readonly CounterpartyFacade $parties,
        private readonly CashPostingSettings $settings,
        private readonly CashReconciliation $history,
    ) {
    }

    #[Route('/balance/cash', name: 'balance_cash', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $companyId = $this->active->getActiveCompany()->getId() ?? throw $this->createAccessDeniedException();
        $actor = $this->access->actor($companyId, 'manage');
        $sourceId = $request->query->getString('source') ?: null;
        $page = max(1, min(1000000, $request->query->getInt('page', 1)));
        if (null !== $sourceId && !Uuid::isValid($sourceId)) {
            throw $this->createNotFoundException();
        }
        if ($request->isMethod('POST')) {
            $input = $request->request;
            if (!$this->isCsrfTokenValid('cash_settings_'.$companyId, $input->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $action = $input->getString('action');
            try {
                $revision = $input->getInt('revision', -1);
                if ('history' === $action) {
                    $date = $input->getString('through');
                    $count = $this->history->apply($companyId, $actor, $date, $input->getString('digest'));
                    $this->addFlash('success', sprintf('Передано на обработку операций ДДС — %d.', $count));

                    return $this->redirectToRoute('balance_cash', ['through' => $date]);
                }
                match ($action) {
                    'enable', 'disable' => $this->settings->save($companyId, $actor, $revision, [], 'enable' === $action),
                    'rule' => $this->settings->save($companyId, $actor, $revision, [$input->getString('key') => $input->getString('account')], null, $input->getString('source')),
                    default => throw new BalanceLedgerException('Неизвестное действие.'),
                };
                $this->addFlash('success', 'Настройки проводок сохранены.');
            } catch (BalanceLedgerException $e) {
                $this->addFlash('danger', $e->getMessage());
            }

            return $this->redirectToRoute('balance_cash', ['page' => $page, 'source' => $sourceId]);
        }
        $this->balance->ensureStandardChart($companyId);
        $book = $this->query->book($companyId);
        if (!$book || !$book['start_date'] || !$book['currency']) {
            $this->addFlash('warning', 'Сначала выберите дату начала учета и валюту.');

            return $this->redirectToRoute('balance_setup');
        }
        $settings = $this->settings->read($companyId);
        $date = $request->query->getString('through');
        $report = '' !== $date && $book['initialized'] ? $this->history->report($companyId, $date) : null;
        $today = CashPostingSettings::today();
        $choices = $this->settings->choices($companyId);
        $accounts = array_column($this->cash->listMoneyAccounts($companyId, false, $book['currency']), null, 'id');
        $categories = array_column($this->cash->getCashflowCategoryTree($companyId), 'name', 'id');
        $sources = $this->cash->balanceSources($companyId, $book['start_date'], CashPostingSettings::today(), $sourceId, 51, ($page - 1) * 50);
        $more = count($sources) > 50;
        $sources = array_slice($sources, 0, 50);
        $states = $this->query->cashStates($companyId, array_column($sources, 'id'));
        $parties = $this->parties->getLabelsByIds($companyId, array_values(array_filter(array_column($sources, 'counterpartyId'))));
        $rows = [];
        foreach ($sources as $source) {
            $state = $states[$source['id']] ?? null;
            $lines = [];
            $status = 'Готово к проведению';
            try {
                $lines = CashPostingSettings::preview($source, $book['currency'], $settings['rules'], $choices);
                if (null !== $state && null !== $state['document_id']) {
                    $status = $state['fingerprint'] === ProcessCashPostingAction::fingerprint($source['date'], $lines) ? 'Проведено' : 'Требуется замена проводки';
                }
                $status = isset($state['due']) ? 'Ожидает обработки' : ($state['failure'] ?? $status);
            } catch (BalanceLedgerException $e) {
                $status = $e->getMessage();
            }
            $rows[] = $source + ['lines' => $lines, 'keys' => CashPostingSettings::keys($source), 'status' => $status, 'document' => $state['document_id'] ?? null];
        }

        return $this->render('balance/cash.html.twig', compact('report', 'today', 'companyId', 'book', 'settings', 'choices', 'accounts', 'categories', 'parties', 'rows', 'page', 'more', 'sourceId') + ['permissions' => $this->access->permissions($companyId)]);
    }
}
