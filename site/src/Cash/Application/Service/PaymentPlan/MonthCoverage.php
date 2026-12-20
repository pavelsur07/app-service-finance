<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\PaymentPlan;

/** Сверка по исходной и текущей датам сохраняет переносы между месяцами. */
final class MonthCoverage
{
    /** @var array<string,array<string,mixed>> */
    private array $keys = [];

    /** @var array<string,list<array{string,array<string,mixed>}>> */
    private array $dates = [];

    /** @param array<string,mixed> $row */
    public function add(array $row): void
    {
        if (isset($row['key'])) {
            $this->keys[$row['key']] = $row;
        }
        foreach (['date', 'original', 'occurrence', 'moved'] as $field) {
            if (isset($row[$field])) {
                $date = $row[$field];
                $this->dates[$this->group($row, $date)][] = [$date, $row];
            }
        }
    }

    /** @param array<string,mixed> $row */
    private function group(array $row, string $date): string
    {
        return implode('|', [$row['category'], $row['currency'], $row['type'], substr($date, 0, 7)]);
    }

    /** @param array<string,mixed> $row
     * @return array{reason:string,id:?string,date:string}|null
     */
    public function conflict(array $row, string $date): ?array
    {
        $found = $this->keys[$row['key']] ?? null;
        if (!$found) {
            foreach ($this->dates[$this->group($row, $date)] ?? [] as [$day, $candidate]) {
                if (abs((int) substr($day, 8) - (int) substr($date, 8)) > 3) {
                    continue;
                }
                $party = $row['counterparty'] ?? null;
                $otherParty = $candidate['counterparty'] ?? null;
                if (null !== $party && null !== $otherParty && $party !== $otherParty) {
                    continue;
                }
                $purpose = mb_strtolower(trim($row['purpose'] ?? ''));
                $other = mb_strtolower(trim($candidate['purpose'] ?? $candidate['comment'] ?? ''));
                $differentText = null === $party && null === $otherParty && '' !== $purpose && '' !== $other && $purpose !== $other;
                if ($differentText && ('FACT' === $candidate['status'] || isset($candidate['key']))) {
                    continue;
                }
                if ($differentText || $party !== $otherParty) {
                    if (0 !== bccomp($row['amount'], $candidate['amount'], 2)) {
                        continue;
                    }

                    return ['reason' => 'Возможное совпадение по сумме и дате', 'id' => $candidate['id'] ?? null, 'date' => $candidate['date']];
                }
                $found = $candidate;
                break;
            }
        }
        if (!$found) {
            return null;
        }
        $reason = match ($found['status']) {
            'FACT' => 'Есть операция ДДС',
            'CANCELED' => 'Уже отменено',
            'PAID' => 'Уже оплачено',
            default => isset($found['series']) ? 'Есть повтор' : 'Уже в плане',
        };

        return ['reason' => $reason, 'id' => $found['id'] ?? null, 'date' => $found['date']];
    }
}
