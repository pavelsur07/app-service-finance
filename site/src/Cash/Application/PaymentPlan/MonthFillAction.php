<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

use App\Cash\Application\DTO\PaymentPlanDTO;
use App\Cash\Application\Service\PaymentPlan\ForecastBalanceService;
use App\Cash\Application\Service\PaymentPlan\MonthCoverage;
use App\Cash\Application\Service\PaymentPlan\MonthPatterns;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanDtoApplier;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanHistory;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanService;
use App\Cash\Application\Service\PaymentPlan\TimelinePlanEditor;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Infrastructure\Query\MonthFillQuery;
use App\Cash\Infrastructure\Query\PaymentTimelineQuery;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class MonthFillAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private MonthFillQuery $query,
        private MonthPatterns $patterns,
        private PaymentTimelineQuery $timeline,
        private ForecastBalanceService $forecast,
        private PaymentPlanHistory $history,
        private PaymentPlanService $service,
        private PaymentPlanDtoApplier $applier,
        private TimelinePlanEditor $editor,
        private MaterializeRecurringPaymentPlansAction $recurring,
        private CashflowCategoryRepository $categories,
        private MoneyAccountRepository $accounts,
    ) {
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function __invoke(Company $company, string $actor, array $input, \DateTimeImmutable $today): array
    {
        $mode = $input['mode'] ?? null;
        $month = TimelinePlanEditor::date((is_string($input['month'] ?? null) ? $input['month'] : '').'-01');
        if ($month < $today->modify('first day of this month') || $month->diff($today)->days > 3660 || !in_array($mode, ['suggest', 'preview', 'apply'], true)) {
            throw new \DomainException('Выберите текущий или будущий месяц в пределах десяти лет.');
        }
        $from = max($month, $today);
        $end = $month->modify('last day of this month');
        if ('apply' !== $mode) {
            return $this->forecast->snapshot(fn () => $this->prepare($company, $input, $month, $from, $end, $today));
        }

        return $this->em->wrapInTransaction(function () use ($company, $actor, $input, $month, $from, $end, $today): array {
            $request = TimelinePlanEditor::id($input['request'] ?? null);
            $id = (string) $company->getId();
            $db = $this->em->getConnection();
            $db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$id.':timeline:'.$actor]);
            $db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['recurrence:'.$id]);
            $this->em->lock($company, LockMode::PESSIMISTIC_WRITE);
            $retry = $db->fetchAssociative(<<<'SQL'
                SELECT h.batch_id AS undo, COUNT(*) AS created, bool_or(h.undone) AS undone FROM payment_plan p
                JOIN payment_plan_change h ON h.company_id=p.company_id AND h.plan_id=p.id
                WHERE p.company_id=? AND p.source='AUTOFILL' AND p.external_id=? AND h.actor_id=? AND h.old_date IS NULL
                GROUP BY h.batch_id
                SQL, [$id, $request, $actor]);
            if ($retry && $retry['undone']) {
                throw new \DomainException('Это заполнение уже отменено.');
            }
            if ($retry) {
                unset($retry['undone']);

                return $retry;
            }
            $result = $this->prepare($company, $input, $month, $from, $end, $today);
            if ($result['review'] !== ($input['review'] ?? null)) {
                throw new \DomainException('Прогноз изменился. Повторите предпросмотр.');
            }
            $batch = Uuid::uuid7()->toString();
            foreach (array_chunk($result['plans'], 100, true) as $chunk) {
                foreach ($chunk as $key => $plan) {
                    $plan->markAutofill($request, $key);
                    if ($plan->getRecurrenceRule()) {
                        $this->em->persist($plan->getRecurrenceRule());
                    }
                    $this->em->persist($plan);
                }
                $this->em->flush();
                foreach ($chunk as $plan) {
                    $this->history->record($plan, $actor, [], $batch);
                }
            }

            return ['undo' => $batch, 'created' => count($result['plans'])];
        });
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function prepare(Company $company, array $input, \DateTimeImmutable $month, \DateTimeImmutable $from, \DateTimeImmutable $end, \DateTimeImmutable $today): array
    {
        $id = (string) $company->getId();
        $until = $end;
        $rows = $input['rows'] ?? [];
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \DomainException('Проверьте выбранные строки.');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['key'] ?? null)) {
                throw new \DomainException('Проверьте выбранные предложения.');
            }
            if (isset($row['until'])) {
                $until = max($until, TimelinePlanEditor::date($row['until']));
                if ($until > $end->modify('+2 years')) {
                    throw new \DomainException('Повторы доступны на два года.');
                }
            }
        }
        // Уже созданный повтор мог быть перенесён за дату окончания серии.
        $until = $until->modify('last day of this month');
        $evidence = $this->query->evidence($id, $today, $month, $until);
        $coverage = new MonthCoverage();
        foreach ($evidence->occupied as $existing) {
            $coverage->add($existing);
        }
        $virtual = [];
        foreach ($this->recurring->missing($company, $today, $until) as $occurrence) {
            $state = $this->history->state($occurrence) + ['series' => true];
            $coverage->add($state);
            if ('TRANSFER' !== $state['type']) {
                $virtual[] = $state;
            }
        }
        $accounts = $categories = $options = $items = [];
        foreach ($this->accounts->findByFilters($company, null, null, true, null, []) as $account) {
            $accounts[$account->getId()] = $account;
            $options[] = ['id' => $account->getId(), 'name' => $account->getName(), 'currency' => $account->getCurrency()];
        }
        foreach ($this->categories->findTreeByCompany($company) as $category) {
            $categories[$category->getId()] = $category;
        }
        foreach ($this->patterns->suggest($evidence->history, $today, $month) as $item) {
            if ($item['date'] < $from->format('Y-m-d') || !isset($categories[$item['category']]) || $item['type'] !== $this->service->resolveTypeByCategory($categories[$item['category']])) {
                continue;
            }
            $item['blocked'] = $coverage->conflict($item, $item['date']);
            if ($item['blocked']) {
                $item['selected'] = false;
            }
            if (!isset($accounts[$item['account']])) {
                $item['account'] = null;
                $item['selected'] = false;
            }
            $items[$item['key']] = $item;
        }
        if ('suggest' === $input['mode']) {
            return ['items' => array_values($items), 'accounts' => $options];
        }
        if (!$rows) {
            throw new \DomainException('Выберите платежи.');
        }
        $plans = $states = [];
        foreach ($rows as $row) {
            $key = $row['key'];
            $item = $items[$key] ?? throw new \DomainException('Подбор изменился. Обновите предложения.');
            $date = TimelinePlanEditor::date($row['date'] ?? null);
            if ($date < $from || $date > $end || !is_string($row['amount'] ?? null)) {
                throw new \DomainException('Проверьте сумму и дату в выбранном месяце.');
            }
            $dto = new PaymentPlanDTO();
            $dto->cashflowCategory = $categories[$item['category']];
            $dto->currency = $item['currency'];
            $dto->comment = $item['purpose'] ?? null;
            $dto->amount = $row['amount'];
            $dto->plannedAt = $dto->expectedAt = $date;
            if (isset($row['account'])) {
                $dto->moneyAccount = $accounts[TimelinePlanEditor::id($row['account'])] ?? throw new NotFoundHttpException();
                if ($dto->moneyAccount->getCurrency() !== $dto->currency) {
                    throw new \DomainException('Выберите счёт в валюте платежа.');
                }
            }
            if (isset($item['counterparty'])) {
                // Идентификатор только из проверенной истории компании, не из тела запроса.
                $dto->counterparty = $this->em->getReference(Counterparty::class, $item['counterparty']);
            }
            $seed = new PaymentPlan(Uuid::uuid7()->toString(), $company, $dto->cashflowCategory, $date, $dto->amount);
            $this->applier->apply($seed, $company, $dto, true);
            $repeat = ['date' => $row['date']];
            if (isset($row['until'])) {
                if ('monthly' !== $item['frequency']) {
                    throw new \DomainException('Повтор доступен для ежемесячных предложений.');
                }
                $repeat += ['repeat' => 'MONTHLY', 'until' => $row['until']];
            }
            foreach ($this->editor->expand($seed, $repeat) as $plan) {
                $state = $this->history->state($plan);
                $item['amount'] = $state['amount'];
                $item['key'] = MonthPatterns::occurrenceKey($item['pattern'], $state['date']);
                if ($item['blocked'] || $coverage->conflict($item, $state['date'])) {
                    throw new \DomainException('Есть совпадение в плане или ДДС. Обновите предложения и проверьте даты повторов.');
                }
                if (isset($plans[$item['key']])) {
                    throw new \DomainException('Предложение выбрано дважды.');
                }
                $plans[$item['key']] = $plan;
                $states[] = $state;
            }
        }
        $snapshot = $this->timeline->snapshot($id, $from, $end, $today, []);
        array_push($snapshot['items'], ...$virtual);
        $before = $this->summary($snapshot, $from, $end, $today);
        array_push($snapshot['items'], ...$states);
        $after = $this->summary($snapshot, $from, $end, $today);
        $review = hash('sha256', json_encode([$id, $rows, $states, $before, $after], \JSON_THROW_ON_ERROR));

        return compact('before', 'after', 'review') + ['count' => count($plans)] + ('apply' === $input['mode'] ? ['plans' => $plans] : []);
    }

    /** @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     */
    private function summary(array $snapshot, \DateTimeImmutable $from, \DateTimeImmutable $end, \DateTimeImmutable $today): array
    {
        $data = $this->timeline->calculate($snapshot, $from, $end, $today, true);
        if (isset($data['unavailableReason'])) {
            throw new \DomainException($data['unavailableReason']);
        }
        $result = array_intersect_key($data, array_flip(['opening', 'inflow', 'outflow', 'closing', 'excluded']));
        foreach ($data['series'] as $date => $amount) {
            if ($date >= $from->format('Y-m-d') && $date <= $end->format('Y-m-d')
                && (!isset($result['minimum']) || bccomp($amount, $result['minimum']['amount'], 2) < 0)) {
                $result['minimum'] = compact('date', 'amount');
            }
        }
        $result['currencyClosing'] = $data['currencyClosing'];
        $result['accountClosing'] = [];
        foreach ($data['accountSeries'] as $id => $series) {
            $result['accountClosing'][$id] = [
                'amount' => $series[$end->format('Y-m-d')],
                'currency' => $data['accountCurrencies'][$id],
                'name' => $data['accounts'][$id],
            ];
        }
        $result['currencyGaps'] = array_filter($data['currencyGaps']);
        $result['accountGaps'] = array_filter($data['accountGaps']);
        $result['gap'] = $data['gap'];

        return $result;
    }
}
