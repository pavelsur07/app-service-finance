<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\PaymentPlan;

/** На входе только факты шести завершённых месяцев. */
final class MonthPatterns
{
    /** @param list<array<string,mixed>> $facts
     * @return list<array<string,mixed>>
     */
    public function suggest(array $facts, \DateTimeImmutable $today, \DateTimeImmutable $month): array
    {
        $groups = $result = [];
        foreach ($facts as $fact) {
            $party = $fact['counterparty'] ?? mb_strtolower(trim($fact['purpose'] ?? ''));
            $key = implode('|', [$fact['category'], $party, $fact['type'], $fact['currency']]);
            $groups[$key][] = $fact;
        }
        foreach ($groups as $key => $rows) {
            usort($rows, static fn ($a, $b) => $a['date'] <=> $b['date']);
            $byMonth = [];
            foreach ($rows as $row) {
                $byMonth[substr($row['date'], 0, 7)][] = $row;
            }
            $counts = array_map('count', $byMonth);
            if (count($byMonth) >= 3 && count($rows) >= 10 && $this->weekly($rows)) {
                $weekday = (int) (new \DateTimeImmutable($rows[0]['date']))->format('N');
                $first = $month->modify('+'.(($weekday - (int) $month->format('N') + 7) % 7).' days');
                for ($d = $first; $d < $month->modify('+1 month'); $d = $d->modify('+7 days')) {
                    $result[] = $this->proposal($rows, $today, $d, 'weekly', $key, $d->format('d'));
                }
                continue;
            }
            if (count($byMonth) >= 3 && 1 === max($counts)) {
                $result[] = $this->monthly($rows, $today, $month, $key, '1');
                continue;
            }
            $doubleMonths = array_keys($counts, 2, true);
            if (count($counts) >= 4 && 2 === max($counts) && 1 === count($doubleMonths)) {
                // Один дополнительный платёж. При равном расстоянии не угадываем.
                $double = $doubleMonths[0];
                $regular = array_column(array_diff_key($byMonth, [$double => true]), 0);
                \assert([] !== $regular);
                $days = $this->days($regular);
                sort($days);
                $usual = $days[intdiv(count($days), 2)];
                [$earlyDay, $lateDay] = $this->days($byMonth[$double]);
                $first = abs($usual - $earlyDay);
                $second = abs($usual - $lateDay);
                if ($first !== $second) {
                    $index = $first < $second ? 0 : 1;
                    $byMonthCopy = $byMonth;
                    $byMonthCopy[$double] = [$byMonth[$double][$index]];
                    $result[] = ['confidence' => 'medium', 'selected' => false] + $this->monthly(array_column($byMonthCopy, 0), $today, $month, $key, '1');
                    $byMonth = [$double => [1 - $index => $byMonth[$double][1 - $index]]];
                }
            }
            if (2 === max($counts) && count($doubleMonths) >= 3) {
                $pairs = array_filter($byMonth, static fn ($pair) => 2 === count($pair));
                $early = array_column($pairs, 0);
                $late = array_column($pairs, 1);
                if ($early && $late && min($this->days($late)) - max($this->days($early)) > 0) {
                    $result[] = $this->monthly($early, $today, $month, $key, '1');
                    $result[] = $this->monthly($late, $today, $month, $key, '2');
                    continue;
                }
            }
            // Не навязываем регулярность неоднозначным группам.
            foreach ($byMonth[$today->modify('first day of last month')->format('Y-m')] ?? [] as $i => $row) {
                $date = $month->setDate((int) $month->format('Y'), (int) $month->format('m'), min((int) substr($row['date'], 8), (int) $month->format('t')));
                $result[] = $this->proposal([$row], $today, $date, 'once', $key, (string) ($i + 1));
            }
        }
        usort($result, static fn ($a, $b) => [$a['date'], $a['key']] <=> [$b['date'], $b['key']]);

        return $result;
    }

    /** @param non-empty-list<array<string,mixed>> $rows */
    private function weekly(array $rows): bool
    {
        $previous = null;
        foreach ($rows as $row) {
            $date = new \DateTimeImmutable($row['date']);
            if ($previous && 7 !== $previous->diff($date)->days) {
                return false;
            }
            $previous = $date;
        }

        return true;
    }

    /** @param non-empty-list<array<string,mixed>> $rows
     * @return non-empty-list<int>
     */
    private function days(array $rows): array
    {
        return array_map(static fn ($row) => (int) substr($row['date'], 8), $rows);
    }

    /** @param non-empty-list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function monthly(array $rows, \DateTimeImmutable $today, \DateTimeImmutable $month, string $key, string $slot): array
    {
        $days = $this->days($rows);
        sort($days);
        $day = $days[intdiv(count($days), 2)];
        $date = $month->modify('+'.(min($day, (int) $month->format('t')) - 1).' days');

        return $this->proposal($rows, $today, $date, 'monthly', $key, $slot);
    }

    /** @param non-empty-list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function proposal(array $rows, \DateTimeImmutable $today, \DateTimeImmutable $date, string $frequency, string $key, string $slot): array
    {
        $last = $rows[array_key_last($rows)];
        $months = count(array_unique(array_map(static fn ($row) => substr($row['date'], 0, 7), $rows)));
        $amounts = array_map(static fn ($row) => bcadd($row['amount'], '0', 2), $rows);
        $recent = array_slice($amounts, -3);
        usort($amounts, static fn ($a, $b) => bccomp($a, $b, 2));
        $i = intdiv(count($amounts), 2);
        $amount = bcround(bcdiv(bcadd($amounts[$i], $amounts[intdiv(count($amounts) - 1, 2)], 2), '2', 3), 2);
        if (3 === count($recent) && 1 === count(array_unique($recent))) {
            $amount = $recent[0];
        }
        $outside = static fn (string $value): bool => bccomp($value, bcmul($amount, '1.1', 3), 3) > 0 || bccomp($value, bcmul($amount, '0.9', 3), 3) < 0;
        $outlier = $outside($last['amount']);
        $stale = $last['date'] < $today->modify('first day of -2 months')->format('Y-m-d');
        $stable = 'weekly' === $frequency || max(array_map(static fn ($day) => abs($day - (int) $date->format('d')), $this->days($rows))) <= 3;
        $confidence = $months < 3 ? 'low' : ($months >= 5 && !$stale && $stable && !array_filter($amounts, $outside) ? 'high' : 'medium');
        $selected = 'high' === $confidence && 'OUTFLOW' === $last['type'];
        $history = array_map(static fn ($row) => ['date' => $row['date'], 'amount' => $row['amount']], $rows);
        $pattern = hash('sha256', implode('|', [$key, $frequency, $slot]));
        $key = self::occurrenceKey($pattern, $date->format('Y-m-d'));

        return ['key' => $key, 'date' => $date->format('Y-m-d')] + compact('pattern', 'amount', 'history', 'months', 'stale', 'outlier', 'frequency', 'confidence', 'selected') + array_intersect_key($last, array_flip(['type', 'account', 'currency', 'category', 'article', 'counterparty', 'party', 'purpose']));
    }

    public static function occurrenceKey(string $pattern, string $date): string
    {
        return hash('sha256', substr($date, 0, 7).'|'.$pattern);
    }
}
