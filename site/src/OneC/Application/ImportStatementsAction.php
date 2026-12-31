<?php

declare(strict_types=1);

namespace App\OneC\Application;

use App\Cash\Application\DTO\BankStatementDayInput;
use App\Cash\Application\DTO\BankStatementLineInput;
use App\Cash\Application\DTO\StatementImportSummary;
use App\Cash\Facade\CashFacade;
use App\OneC\Message\ImportPackage;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

final readonly class ImportStatementsAction
{
    public function __construct(private EntityManagerInterface $em, private CashFacade $cash, private ReconcileStatementsAction $reconcile)
    {
    }

    /**
     * @param array<string,mixed> $header
     * @param iterable<list<mixed>> $parts
     *
     * @return array<string,mixed>
     */
    public function __invoke(ImportPackage $message, array $header, iterable $parts, bool $preview = false): array
    {
        $company = $message->companyId;
        $db = $this->em->getConnection();
        $accounts = $db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT guid, organization_guid, money_account_id, currency, number FROM onec_bank_account
            WHERE connection_id = ? AND present AND organization_guid IN
                (SELECT CAST(jsonb_array_elements_text(CAST(? AS jsonb)) AS uuid)) ORDER BY money_account_id FOR SHARE
            SQL, [$message->connectionId, $header['organization_guids']]);
        $balances = array_column(json_decode($header['balances'], true, flags: \JSON_THROW_ON_ERROR), null, 'bank_account_guid');
        if (array_diff_key($balances, $accounts) || array_diff_key($accounts, $balances)) {
            return ['code' => 'account_mismatch', 'error' => 'Состав счетов не совпадает с остатками. Повторите рукопожатие и выгрузку.'];
        }
        foreach ($accounts as $guid => $account) {
            $balance = $balances[$guid];
            if (isset($balance['organization_guid']) && ($balance['organization_guid'] !== $account['organization_guid']
                || $balance['number'] !== $account['number'] || $balance['currency'] !== $account['currency'])) {
                return ['code' => 'account_mismatch', 'error' => 'Реквизиты счёта отличаются от рукопожатия.'];
            }
            $id = $account['money_account_id'];
            if (null !== $id && !$this->cash->lockAvailableStatementTarget($company, $id, $account['currency'])) {
                return ['code' => 'account_unavailable', 'error' => 'Проверьте активность, валюту и источник привязанного денежного счёта.'];
            }
        }
        if ($preview) {
            $header['snapshot_complete'] = false;

            return ($this->reconcile)($message, $header, $accounts, $parts, null)
                + ['reconciliation' => $this->balances($company, $header, $accounts, $balances)];
        }
        $log = $this->cash->startStatementImportLog($company, 'onec');
        $stale = $created = $duplicates = $errors = $skipped = $unlinked = 0;
        $matched = \count(array_filter(array_column($accounts, 'money_account_id')));
        try {
            $this->em->flush();
            if ($header['reconcile']) {
                $result = ($this->reconcile)($message, $header, $accounts, $parts, $log);
                $this->cash->finishStatementImportLog($company, $log, new StatementImportSummary(\count($accounts), $matched, $result['created'] ?? 0, $result['duplicates'] ?? 0, $result['errors'] ?? 1));

                return $result + ['matched' => $matched, 'reconciliation' => $this->balances($company, $header, $accounts, $balances)];
            }
            $issues = [];
            $unknown = false;
            $scopes = array_fill_keys(json_decode($header['organization_guids'], true, flags: \JSON_THROW_ON_ERROR),
                ['stale' => 0, 'created' => 0, 'duplicates' => 0, 'skipped' => 0, 'errors' => 0, 'unlinked' => 0]);
            $coverage = [];
            foreach ($db->fetchAllAssociative(<<<'SQL'
                SELECT organization_guid, period_from, period_to FROM onec_coverage
                WHERE connection_id = ? AND snapshot_at >= ? AND period_from <= ? AND period_to >= ?
                SQL, [$message->connectionId, $header['snapshot_at'], $header['period_to'], $header['period_from']]) as $period) {
                $coverage[$period['organization_guid']][] = $period;
            }
            $owners = [];
            foreach ($accounts as $account) {
                if (null !== $account['money_account_id']) {
                    $owners[$account['money_account_id']] = $account['organization_guid'];
                }
            }
            $part = 0;
            foreach ($parts as $documents) {
                ++$part;
                $days = [];
                $ids = [];
                foreach ($documents as $doc) {
                    if (\is_string($doc->guid ?? null) && Uuid::isValid($doc->guid)) {
                        $guid = Uuid::fromString($doc->guid)->toString();
                        $ids[] = $header['base_id'].':'.$guid;
                        $ids[] = $guid; // До появления 2.0 ключ не содержал базу.
                    }
                }
                $known = $db->fetchFirstColumn('SELECT guid FROM onec_movement WHERE connection_id = ? AND guid IN (SELECT v::uuid FROM jsonb_array_elements_text(?::jsonb) v WHERE length(v) = 36)', [$message->connectionId, json_encode($ids, \JSON_THROW_ON_ERROR)]);
                $existing = $this->cash->findStatementMovements($company, 'onec', $ids);
                foreach ($documents as $index => $doc) {
                    $bank = \is_string($doc->bank_account_guid ?? null) ? strtolower($doc->bank_account_guid) : '';
                    $account = $accounts[$bank] ?? null;
                    if (!$doc instanceof \stdClass || null === $account || !self::valid($doc, $account['organization_guid'], $header['period_from'], $header['period_to'])) {
                        ++$errors;
                        $unknown = true;
                        if (\count($issues) < 100) {
                            $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => 'invalid_movement'];
                        }
                        continue;
                    }
                    $org = $account['organization_guid'];
                    $target = $account['money_account_id'];
                    $guid = Uuid::fromString($doc->guid)->toString();
                    $externalId = $header['base_id'].':'.$guid;
                    foreach ($coverage[$org] ?? [] as $period) {
                        if ($period['period_from'] <= $doc->date && $doc->date <= $period['period_to'] && !isset($existing[$externalId]) && !isset($existing[$guid])) {
                            ++$stale;
                            ++$scopes[$org]['stale'];
                            continue 2;
                        }
                    }
                    if (\in_array($guid, $known, true) && !isset($existing[$externalId]) && !isset($existing[$guid])) {
                        ++$errors;
                        ++$scopes[$org]['errors'];
                        if (\count($issues) < 100) {
                            $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => 'movement_changed'];
                        }
                        continue;
                    }
                    $previous = $existing[$externalId] ?? $existing[$guid] ?? null;
                    $skip = !$doc->posted || $doc->deletion_mark || false === ($doc->bank_confirmed ?? null);
                    if (null !== $previous && null === $previous['deleted_at'] && null !== $target && isset($balances[$bank]['incoming'])
                        && ($skip || self::changed($previous, $target, $doc))) {
                        ++$errors;
                        ++$scopes[$org]['errors'];
                        if (\count($issues) < 100) {
                            $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => 'movement_changed'];
                        }
                        continue;
                    }
                    if ($skip) {
                        ++$skipped;
                        ++$scopes[$org]['skipped'];
                        continue;
                    }
                    if (null === $target) {
                        ++$unlinked;
                        ++$scopes[$org]['unlinked'];
                        if (\count($issues) < 100) {
                            $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => 'account_unlinked'];
                        }
                        continue;
                    }
                    if (null !== $previous) {
                        ++$duplicates;
                        ++$scopes[$org]['duplicates'];
                        continue;
                    }
                    $days[$target][$doc->date][] = new BankStatementLineInput(
                        $externalId, 'inflow' === $doc->direction,
                        bcadd($doc->amount, '0', 2), $doc->currency ?? $account['currency'],
                        new \DateTimeImmutable($doc->date), $doc->purpose ?? null,
                        \is_string($doc->counterparty->inn ?? null) ? $doc->counterparty->inn : null,
                        \is_string($doc->counterparty->name ?? null) ? $doc->counterparty->name : null,
                    );
                }
                foreach ($days as $target => $byDate) {
                    $this->cash->lockStatementImportUntilCommit($company, $target);
                    ksort($byDate);
                    foreach ($byDate as $date => $lines) {
                        $day = new BankStatementDayInput(new \DateTimeImmutable($date), $lines);
                        $result = $this->cash->importBankStatementDay($company, $target, 'onec', $day, $log);
                        $scopes[$owners[$target]]['created'] += $result->created;
                        $scopes[$owners[$target]]['duplicates'] += $result->skippedDuplicates;
                        $scopes[$owners[$target]]['errors'] += $result->errors;
                        $created += $result->created;
                        $duplicates += $result->skippedDuplicates;
                        $errors += $result->errors;
                        for ($i = 0; $i < $result->errors && \count($issues) < 100; ++$i) {
                            $issues[] = ['part' => $part, 'document' => null, 'code' => 'currency_mismatch'];
                        }
                    }
                }
                $this->em->clear();
            }
        } catch (\Throwable $e) {
            $this->cash->abandonStatementImportLog($log);
            throw $e;
        }
        $this->cash->finishStatementImportLog($company, $log, new StatementImportSummary(\count($accounts), $matched, $created, $duplicates, $errors));

        $reconciliation = $this->balances($company, $header, $accounts, $balances);

        foreach ($scopes as $org => $stats) {
            $scopes[$org]['success'] = !$unknown && (!$stats['stale'] || $stats['created'] || $stats['duplicates']) && !$stats['errors'] && !$stats['unlinked'];
        }

        return compact('scopes', 'stale', 'reconciliation', 'created', 'duplicates', 'errors', 'skipped', 'unlinked', 'matched', 'issues');
    }

    /**
     * @param array<string,mixed> $header
     * @param array<string,array<string,mixed>> $accounts
     * @param array<string,array<string,mixed>> $balances
     *
     * @return array<string,array<string,mixed>>
     */
    private function balances(string $company, array $header, array $accounts, array $balances): array
    {
        $targets = array_values(array_filter(array_column($accounts, 'money_account_id')));
        $opening = $this->cash->getOpeningBalancesUpToDate($company, new \DateTimeImmutable($header['period_from']), $targets);
        $closing = $this->cash->getClosingBalancesUpToDate($company, new \DateTimeImmutable($header['period_to']), $targets);
        $turnovers = [] === $targets ? [] : $this->cash->sumTurnoversByAccount($company, $targets, new \DateTimeImmutable($header['period_from']), new \DateTimeImmutable($header['period_to']));
        $reconciliation = [];
        foreach ($accounts as $guid => $account) {
            $target = $account['money_account_id'];
            $reconciliation[$guid] = [
                'money_account_id' => $target,
                'incoming' => null === $target ? null : ($turnovers[$target]['inflow'] ?? '0.00'),
                'outgoing' => null === $target ? null : ($turnovers[$target]['outflow'] ?? '0.00'),
                'opening' => $opening[$target] ?? null, 'closing' => $closing[$target] ?? null,
                'opening_delta' => isset($opening[$target]) ? bcsub($balances[$guid]['opening'], $opening[$target], 2) : null,
                'closing_delta' => isset($closing[$target]) ? bcsub($balances[$guid]['closing'], $closing[$target], 2) : null,
            ];
        }

        return $reconciliation;
    }

    /** @param array<string,mixed> $previous */
    private static function changed(array $previous, string $target, \stdClass $doc): bool
    {
        return $previous['money_account_id'] !== $target || $previous['occurred_at'] !== $doc->date
            || $previous['currency'] !== $doc->currency || $previous['direction'] !== strtoupper($doc->direction)
            || 0 !== bccomp($previous['amount'], $doc->amount, 2)
            || (!$previous['imported_description_overridden'] && self::purpose($previous['description']) !== self::purpose($doc->purpose ?? null));
    }

    public static function purpose(?string $value): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", (string) $value));
    }

    private static function validText(mixed $value, int $limit): bool
    {
        return null === $value || (\is_string($value) && mb_strlen($value) <= $limit && !str_contains($value, "\0"));
    }

    public static function valid(\stdClass $doc, string $organization, string $from, string $to): bool
    {
        $date = \is_string($doc->date ?? null) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $doc->date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $doc->date) : false;

        return false !== $date && $date->format('Y-m-d') === $doc->date && $doc->date >= $from && $doc->date <= $to
            && \is_string($doc->guid ?? null) && Uuid::isValid($doc->guid)
            && \is_string($doc->organization_guid ?? null) && strtolower($doc->organization_guid) === $organization
            && \in_array($doc->direction ?? null, ['inflow', 'outflow'], true)
            && \is_bool($doc->posted ?? null) && \is_bool($doc->deletion_mark ?? null)
            && (!isset($doc->bank_confirmed) || \is_bool($doc->bank_confirmed))
            && self::validText($doc->purpose ?? null, 1024)
            && (!isset($doc->counterparty) || $doc->counterparty instanceof \stdClass)
            && self::validText($doc->counterparty->name ?? null, 255)
            && self::validText($doc->counterparty->inn ?? null, 64)
            && (!isset($doc->currency) || \is_string($doc->currency))
            && \is_string($doc->amount ?? null) && preg_match('/^[0-9]{1,16}(?:\.[0-9]{1,2}0*)?$/D', $doc->amount)
            && bccomp($doc->amount, '0', 2) > 0;
    }
}
