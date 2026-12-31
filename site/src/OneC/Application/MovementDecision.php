<?php

declare(strict_types=1);

namespace App\OneC\Application;

final class MovementDecision
{
    /** @param array<string,mixed> $operation */
    public static function version(array $operation): string
    {
        return hash('sha256', json_encode($operation, \JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> */
    public static function normalize(\stdClass $doc, string $currency): array
    {
        $reason = match (true) {
            $doc->deletion_mark => 'deleted',
            !$doc->posted => 'unposted',
            false === ($doc->bank_confirmed ?? null) => 'unconfirmed',
            default => null,
        };
        $source = [
            'bank' => strtolower($doc->bank_account_guid), 'date' => $doc->date,
            'amount' => bcadd($doc->amount, '0', 2), 'direction' => strtoupper($doc->direction),
            'currency' => $doc->currency ?? $currency, 'active' => null === $reason, 'reason' => $reason,
            'posted' => $doc->posted, 'deleted' => $doc->deletion_mark, 'confirmed' => $doc->bank_confirmed ?? true,
        ];
        if (property_exists($doc, 'purpose')) {
            $source['description'] = null === $doc->purpose ? null : trim(str_replace(["\r\n", "\r"], "\n", $doc->purpose));
        }
        if (property_exists($doc, 'counterparty')) {
            $source['party'] = null === $doc->counterparty ? null : [
                'inn' => trim($doc->counterparty->inn ?? ''), 'name' => trim($doc->counterparty->name ?? ''),
            ];
        }

        return $source;
    }

    /**
     * @param array<string,mixed> $current
     * @param array<string,mixed> $base
     * @param array<string,mixed> $next
     *
     * @return array<string,mixed>|null
     */
    public static function merge(array $current, array $base, array $next, bool $resolve = false): ?array
    {
        foreach (['account' => 'money_account_id', 'amount' => 'amount', 'direction' => 'direction', 'currency' => 'currency', 'date' => 'occurred_at'] as $field => $column) {
            $value = $current[$column];
            if ($value === $next[$field] || $value === ($base[$field] ?? null)) {
                continue;
            }
            if ($next[$field] !== ($base[$field] ?? null) || !$next['active']) {
                if ($resolve) {
                    continue;
                }

                return null;
            }
            $next[$field] = $value;
        }
        if ($current['imported_description_overridden']) {
            unset($next['description']);
        }
        if (array_key_exists('party', $next) && isset($base['party_id_known'])) {
            if (array_key_exists('party', $base) && $base['party'] == $next['party']) {
                unset($next['party']);
            } elseif (!$resolve && (!empty($base['party_manual']) || $base['party_id'] !== $current['counterparty_id'])) {
                return null;
            }
        }

        return $next;
    }
}
