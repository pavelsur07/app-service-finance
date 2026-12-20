<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

use App\Cash\Application\Service\PaymentPlan\PaymentPlanHistory;
use App\Cash\Application\Service\PaymentPlan\TimelinePlanEditor;
use App\Cash\Infrastructure\Query\PaymentTimelineQuery;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Company\Entity\Company;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class PreviewTimelineAction
{
    public function __construct(
        private PaymentTimelineQuery $query,
        private PaymentPlanRepository $plans,
        private TimelinePlanEditor $editor,
        private PaymentPlanHistory $history,
    ) {
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function __invoke(Company $company, array $input, \DateTimeImmutable $today): array
    {
        $companyId = (string) $company->getId();
        if ('move' === ($input['action'] ?? null) && true === ($input['drag'] ?? false)) {
            return $this->drag($companyId, $input, $today);
        }
        $accounts = $input['accounts'] ?? [];
        if (!is_array($accounts)) {
            throw new \DomainException('Проверьте счета.');
        }
        $accounts = array_values(array_unique(array_map(TimelinePlanEditor::id(...), $accounts)));
        $end = $today->modify('+60 days');
        $view = $input['viewCurrency'] ?? 'ALL';
        if (!is_string($view)) {
            throw new \DomainException('Проверьте валюту прогноза.');
        }
        $data = $this->query->snapshot($companyId, $today, $end, $today, $accounts, $view);
        $before = $this->effect($data, $today, $end);
        $best = null;
        $action = $input['action'] ?? '';
        if ('create' === $action) {
            foreach ($this->editor->createSeries($company, $input, $today) as $plan) {
                $data['items'][] = $this->history->state($plan);
            }
        } elseif ('move' === $action || 'edit' === $action) {
            $ids = TimelinePlanEditor::ids($input);
            if ('edit' === $action && 1 !== count($ids)) {
                throw new \DomainException('Выберите одну операцию.');
            }
            $date = TimelinePlanEditor::date($input['date'] ?? null);
            foreach ($ids as $id) {
                $item = $data['items'][$id] ?? null;
                if (!$item) {
                    $outside = $this->plans->findOneByIdAndCompanyId($id, $companyId);
                    if (!$outside || $outside->getPlannedAt() <= $end || 'TRANSFER' === $outside->getType()->value) {
                        throw new NotFoundHttpException();
                    }
                    $item = $this->history->state($outside) + [
                        'series' => $outside->getRecurrenceRule()?->getId(),
                        'original' => ($outside->getOriginalDate() ?? $outside->getDocumentDate())->format('Y-m-d'),
                    ];
                }
                if (in_array($item['status'], ['PAID', 'CANCELED'], true) || ($item['matched'] ?? false)) {
                    throw new \DomainException('Операция недоступна.');
                }
                if ('edit' === $action) {
                    $original = $this->plans->findOneByIdAndCompanyId($id, $companyId) ?? throw new NotFoundHttpException();
                    $plan = $this->editor->apply($company, $input, clone $original, $today);
                    $data['items'][$id] = $this->history->state($plan);
                    if (($input['following'] ?? false) && isset($item['series'])) {
                        if (true !== ($input['confirmCurrency'] ?? false) && $this->plans->hasFollowingInOtherCurrency($companyId, $id, $plan->getCurrency())) {
                            throw new \DomainException('Подтвердите сумму и валюту следующих платежей серии.');
                        }
                        foreach ($data['items'] as $key => $other) {
                            if (($other['series'] ?? null) === $item['series'] && $other['original'] > $item['original'] && 'PAID' !== $other['status']) {
                                $data['items'][$key] = ['date' => $other['date']] + $data['items'][$id];
                            }
                        }
                    }
                    continue;
                }
                TimelinePlanEditor::validateMove($item['frozen'], $date, $today);
                $data['items'][$id] = $item;
                if (1 === count($ids) && 'OUTFLOW' === $item['type'] && $item['date'] >= $today->format('Y-m-d')) {
                    $top = $before['amount'];
                    for ($i = 1; $i <= 30; ++$i) {
                        $candidate = $today->modify("+$i days")->format('Y-m-d');
                        if ($candidate <= $item['date']) {
                            continue;
                        }
                        $data['items'][$id]['date'] = $candidate;
                        $amount = $this->effect($data, $today, $end)['amount'];
                        if (bccomp($amount, $top, 2) > 0) {
                            $top = $amount;
                            $best = $candidate;
                        }
                    }
                }
                $data['items'][$id]['date'] = $date->format('Y-m-d');
            }
        } else {
            throw new \DomainException('Выберите действие.');
        }
        $after = $this->effect($data, $today, $end);

        return compact('before', 'after', 'best');
    }

    /** @param array<string,mixed> $data
     * @return array{amount:string,date:string,gap:mixed,excluded:mixed,currencyGaps:mixed,accountGaps:mixed}
     */
    private function effect(array $data, \DateTimeImmutable $today, \DateTimeImmutable $end): array
    {
        $result = $this->query->calculate($data, $today, $end, $today);
        if (isset($result['unavailableReason'])) {
            throw new \DomainException($result['unavailableReason']);
        }
        $date = $today->format('Y-m-d');
        $amount = $result['series'][$date];
        foreach ($result['series'] as $key => $value) {
            if (bccomp($value, $amount, 2) < 0) {
                $date = $key;
                $amount = $value;
            }
        }

        return ['amount' => $amount, 'date' => $date, 'gap' => $result['gap'], 'excluded' => $result['excluded'], 'currencyGaps' => $result['currencyGaps'], 'accountGaps' => array_filter($result['accountGaps'])];
    }

    /**
     * @param array<string,mixed> $input
     *
     * @return array<string,mixed>
     */
    private function drag(string $companyId, array $input, \DateTimeImmutable $today): array
    {
        $ids = TimelinePlanEditor::ids($input);
        $id = $ids[0];
        $date = TimelinePlanEditor::date($input['date'] ?? null);
        $original = TimelinePlanEditor::date($input['original'] ?? null);
        $end = max($today, $original, $date);
        if (1 !== count($ids) || $today->diff($end)->days > 3716) {
            throw new \DomainException('Выберите один платёж в пределах календаря.');
        }
        $snapshot = $this->query->snapshot($companyId, $today, $end, $today, []);
        $item = $snapshot['items'][$id] ?? throw new NotFoundHttpException();
        if ('PAID' === $item['status'] || $item['matched'] || $item['date'] !== $input['original']
            || $item['version'] !== ($input['versions'][$id] ?? null)) {
            throw new \DomainException('Платёж изменён или недоступен. Обновите календарь.');
        }
        TimelinePlanEditor::validateMove($item['frozen'], $date, $today);
        $currency = $item['currency'];
        $before = $this->query->calculate($snapshot, $today, $end, $today, detailCurrency: $currency);
        $snapshot['items'][$id]['date'] = $input['date'];
        $after = $this->query->calculate($snapshot, $today, $end, $today, detailCurrency: $currency);
        if (isset($before['unavailableReason']) || isset($after['unavailableReason'])) {
            throw new \DomainException($before['unavailableReason'] ?? $after['unavailableReason']);
        }
        // Просроченный расход уже учтён сегодня, поступление появится только в новую дату.
        $day = ($original < $today && 'INFLOW' === $item['type'] ? $date : max($today, min($original, $date)))->format('Y-m-d');
        $balances = [
            $this->compare('Компания', 'RUB', $day, $before['series'], $after['series']),
            $this->compare('Все счета '.$currency, $currency, $day, $before['nativeSeries'], $after['nativeSeries']),
        ];
        $account = $item['account'];
        if (null !== $account) {
            $balances[] = $this->compare($snapshot['accounts'][$account], $currency, $day, $before['accountSeries'][$account], $after['accountSeries'][$account]);
        }

        return compact('day', 'balances') + ['excluded' => $after['excluded']];
    }

    /**
     * @param array<string,string> $before
     * @param array<string,string> $after
     *
     * @return array<string,mixed>
     */
    private function compare(string $name, string $currency, string $day, array $before, array $after): array
    {
        $warning = null;
        foreach ($after as $date => $amount) {
            if (bccomp($amount, '0', 2) < 0 && bccomp($amount, $before[$date], 2) < 0
                && (!$warning || bccomp($amount, $warning['amount'], 2) < 0)) {
                $warning = compact('date', 'amount');
            }
        }

        return compact('name', 'currency', 'warning') + ['before' => $before[$day], 'after' => $after[$day]];
    }
}
