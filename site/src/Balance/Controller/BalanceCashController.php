<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Application\CashPostingSettings;
use App\Balance\Application\CashPresetAction;
use App\Balance\Application\CashPresetCatalog;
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
        private readonly CashPresetCatalog $catalog,
        private readonly CashPresetAction $presets,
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
        $advanced = null !== $sourceId || 'advanced' === $request->query->getString('mode');
        $draft = $preview = null;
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
                if ('preview' === $action && $advanced) {
                    throw new BalanceLedgerException('Откройте быструю настройку.');
                }
                $key = $input->getString('key');
                if ('catalog' === $action && '' !== $input->getString('party')) {
                    $party = $input->getString('party');
                    if (!Uuid::isValid($party) || !str_starts_with($key, 'category:')) {
                        throw new BalanceLedgerException('Проверьте статью и контрагента.');
                    }
                    $key = 'party:'.$party.':'.substr($key, 9);
                }
                $changes = [];
                if (in_array($action, ['preview', 'apply'], true)) {
                    foreach ($input->all('changes') as $name => $target) {
                        if (!is_string($name) || !is_string($target)) {
                            throw new BalanceLedgerException('Проверьте назначения.');
                        }
                        if ('' !== $target) {
                            $changes[$name] = $target;
                        }
                    }
                    if ($revision !== $this->settings->read($companyId)['revision']) {
                        throw new BalanceLedgerException('Настройки изменились. Обновите предложения.', 409);
                    }
                }
                match ($action) {
                    'preview' => $preview = $this->presets->preview($companyId, $changes),
                    'apply' => $this->presets->apply($companyId, $actor, $revision, $changes, $input->getString('digest')),
                    'undo' => $this->presets->undo($companyId, $actor, $revision),
                    'catalog' => $this->settings->save($companyId, $actor, $revision, [$key => $input->getString('account')]),
                    'enable', 'disable' => $this->settings->save($companyId, $actor, $revision, [], 'enable' === $action),
                    'rule' => $this->settings->save($companyId, $actor, $revision, [$input->getString('key') => $input->getString('account')], null, $input->getString('source')),
                    default => throw new BalanceLedgerException('Неизвестное действие.'),
                };
                if (null === $preview) {
                    $this->addFlash('success', 'Настройки проводок сохранены.');
                }
            } catch (BalanceLedgerException $e) {
                $this->addFlash('danger', $e->getMessage());
                if ('preview' === $action && isset($changes) && !$advanced && $revision === $this->settings->read($companyId)['revision']) {
                    $draft = $changes;
                }
            }

            if (null === $preview && null === $draft) {
                return $this->redirectToRoute('balance_cash', ['page' => $page, 'source' => $sourceId, 'mode' => $advanced ? 'advanced' : 'quick']);
            }
        }
        if ($request->isMethod('GET')) {
            $this->balance->ensureStandardChart($companyId);
        }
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
        $categories = $advanced ? array_column($this->cash->getCashflowCategoryTree($companyId), 'name', 'id') : [];
        $sources = $advanced ? $this->cash->balanceSources($companyId, $book['start_date'], CashPostingSettings::today(), $sourceId, 51, ($page - 1) * 50) : [];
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

        $plan = $this->catalog->build($companyId);
        $selected = $draft ?? $preview['changes'] ?? $plan['suggestions'];
        $filter = $request->query->getString('filter', 'all');
        $edit = $request->query->getString('edit');
        $filters = ['all' => 'Все', 'ready' => 'Предложено', 'review' => 'Проверить', 'empty' => 'Без правил', 'manual' => 'Вручную', 'saved' => 'По шаблону'];
        $directory = $advanced && '' !== $edit ? $this->parties->getSelectable($companyId) : [];
        $partyKeys = array_filter(array_keys($settings['rules']), static fn ($key) => str_starts_with($key, 'party:'));
        $labels = $this->parties->getLabelsByIds($companyId, array_map(static fn ($key) => explode(':', $key)[1], array_values($partyKeys)));
        foreach ($directory as $party) {
            $labels[$party->id] = $party->label();
        }
        $items = [];
        foreach ($plan['rows'] as $key => $row) {
            $money = str_starts_with($key, 'money:');
            if ($advanced && $money) {
                continue;
            }
            $target = $settings['rules'][$key] ?? null;
            $manual = null !== $target && !in_array($key, $settings['presetKeys'] ?? [], true);
            $options = $advanced ? $row['options'] : array_filter($row['options'], static fn ($id) => !in_array($choices['counter'][$id]->code ?? '', ['ACC_AR_WB', 'ACC_AR_OZON'], true));
            $status = null !== $target ? ($manual ? 'manual' : 'saved') : (isset($plan['suggestions'][$key]) ? 'ready' : ($options ? 'review' : 'empty'));
            if ($advanced && 'all' !== $filter && $status !== $filter) {
                continue;
            }
            $title = $money ? $row['name'] : (str_starts_with($key, 'category:in:') ? 'Приход · ' : 'Расход · ').$row['name'];
            $items[$key] = compact('money', 'options', 'title', 'target', 'status') + $row;
        }
        $exceptions = [];
        foreach ($settings['rules'] as $key => $id) {
            if (str_starts_with($key, 'party:')) {
                [, $partyId,$direction,$category] = explode(':', $key);
                $exceptions[$key] = ['title' => ($labels[$partyId] ?? 'Недоступный контрагент').' · '.('in' === $direction ? 'Приход' : 'Расход').' · '.($categories[$category] ?? 'Без статьи'), 'target' => $id];
            }
        }

        return $this->render('balance/cash.html.twig', compact('selected', 'filters', 'items', 'plan', 'preview', 'advanced', 'directory', 'filter', 'edit', 'exceptions', 'report', 'today', 'companyId', 'book', 'settings', 'choices', 'accounts', 'categories', 'parties', 'rows', 'page', 'more', 'sourceId') + ['permissions' => $this->access->permissions($companyId)]);
    }
}
