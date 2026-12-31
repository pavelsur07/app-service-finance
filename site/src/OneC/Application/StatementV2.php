<?php

declare(strict_types=1);

namespace App\OneC\Application;

use App\OneC\Exception\OneCApiException;
use Opis\JsonSchema\Validator;

final class StatementV2
{
    /** @return list<array<string,string>> */
    public static function balances(\stdClass $part): array
    {
        $schema = json_decode((string) file_get_contents(__DIR__.'/../Contract/v2/schema.json'), flags: \JSON_THROW_ON_ERROR);
        if (!(new Validator())->validate($part, $schema)->isValid()) {
            throw new OneCApiException(422, 'invalid_package', 'Проверьте структуру и поля выписки по схеме 2.0.');
        }
        $rows = [];
        if (str_contains($part->source->configuration.($part->source->configuration_version ?? ''), "\0")) {
            throw new OneCApiException(422, 'invalid_package', 'Недопустимый символ в названии или версии конфигурации.');
        }
        $seen = [];
        foreach ($part->organizations as $org) {
            foreach ($org->statements as $statement) {
                $account = $statement->account;
                $id = strtolower($account->id);
                $b = $statement->balances;
                $closing = bcsub(bcadd($b->opening, $b->incoming, 2), $b->outgoing, 2);
                if (isset($rows[$id]) || 0 !== bccomp($closing, $b->closing, 2)) {
                    throw new OneCApiException(422, 'invalid_package', 'Счёт повторяется или остатки не сходятся с оборотами.');
                }
                foreach ($statement->operations as $line) {
                    $key = strtolower($line->id);
                    if (isset($seen[$key])) {
                        throw new OneCApiException(422, 'invalid_package', 'Идентификатор движения повторяется внутри части.');
                    }
                    $seen[$key] = true;
                    if (\count($seen) > 500 || $line->currency !== $account->currency
                        || $line->operation_date < $part->period->from || $line->operation_date > $part->period->to) {
                        throw new OneCApiException(422, 'invalid_package', 'Проверьте период, валюту и лимит 500 операций на часть.');
                    }
                }
                // Эти поля сверяются между частями и с реестром при импорте.
                $rows[$id] = [
                    'bank_account_guid' => $id, 'organization_guid' => strtolower($org->id),
                    'number' => $account->number, 'currency' => $account->currency,
                    'opening' => $b->opening, 'closing' => $b->closing, 'incoming' => $b->incoming, 'outgoing' => $b->outgoing,
                    'configuration' => $part->source->configuration, 'configuration_version' => $part->source->configuration_version ?? '',
                ];
            }
        }
        if ([] === $rows) {
            throw new OneCApiException(422, 'invalid_package', 'В выписке нужен хотя бы один банковский счёт.');
        }
        ksort($rows);

        return array_values($rows);
    }

    /** @return list<\stdClass> */
    public static function documents(\stdClass $part): array
    {
        $documents = [];
        foreach ($part->organizations as $org) {
            foreach ($org->statements as $statement) {
                foreach ($statement->operations as $line) {
                    $document = (object) [
                        'guid' => $line->id, 'organization_guid' => $org->id, 'bank_account_guid' => $statement->account->id,
                        'date' => $line->operation_date, 'direction' => 'incoming' === $line->direction ? 'inflow' : 'outflow',
                        'amount' => $line->amount, 'currency' => $line->currency,
                        'posted' => true === $line->status->posted, 'deletion_mark' => false !== $line->status->deletion_mark,
                        'bank_confirmed' => 'unconfirmed' !== $line->status->confirmation,
                        'purpose' => isset($line->purpose) ? mb_substr($line->purpose, 0, 1024) : null,
                        'counterparty' => $line->counterparty ?? null,
                    ];
                    if ('reconcile_v1' === ($part->sync_mode ?? null)) {
                        $document->posted = $line->status->posted;
                        $document->deletion_mark = $line->status->deletion_mark;
                        foreach (['purpose', 'counterparty'] as $field) {
                            if (!property_exists($line, $field)) {
                                unset($document->$field);
                            }
                        }
                    }
                    $documents[] = $document;
                }
            }
        }

        return $documents;
    }
}
