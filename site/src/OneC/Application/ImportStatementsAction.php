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
    public function __construct(private EntityManagerInterface $em, private CashFacade $cash)
    {
    }

    /**
     * @param array<string,mixed> $header
     * @param iterable<list<mixed>> $parts
     *
     * @return array<string,mixed>
     */
    public function __invoke(ImportPackage $message, array $header, iterable $parts): array
    {
        $company = $message->companyId;
        $db = $this->em->getConnection();
        $accounts = $db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT guid, organization_guid, money_account_id, currency, number, import_from FROM onec_bank_account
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
        $log = $this->cash->startStatementImportLog($company, 'onec');
        $created = $duplicates = $errors = $closed_period = $skipped = $before_start = $unlinked = 0;
        $matched = \count(array_filter(array_column($accounts, 'money_account_id')));
        try {
            $this->em->flush();
            $issues = [];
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
                $existing = $this->cash->findStatementMovements($company, 'onec', $ids);
                foreach ($documents as $index => $doc) {
                    $bank = \is_string($doc->bank_account_guid ?? null) ? strtolower($doc->bank_account_guid) : '';
                    $account = $accounts[$bank] ?? null;
                    if (!$doc instanceof \stdClass || null === $account || !$this->valid($doc, $account['organization_guid'], $header['period_from'], $header['period_to'])) {
                        ++$errors;
                        if (\count($issues) < 100) {
                            $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => 'invalid_movement'];
                        }
                        continue;
                    }
                    $target = $account['money_account_id'];
                    $guid = Uuid::fromString($doc->guid)->toString();
                    $externalId = $header['base_id'].':'.$guid;
                    $previous = $existing[$externalId] ?? $existing[$guid] ?? null;
                    $skip = !$doc->posted || $doc->deletion_mark || false === ($doc->bank_confirmed ?? null);
                    if (null !== $previous && null === $previous['deleted_at'] && null !== $target && isset($balances[$bank]['incoming'])
                        && ($skip || self::changed($previous, $target, $doc))) {
                        ++$errors;
                        if (\count($issues) < 100) {
                            $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => 'movement_changed'];
                        }
                        continue;
                    }
                    if ($skip) {
                        ++$skipped;
                        continue;
                    }
                    if (null === $target) {
                        ++$unlinked;
                        if (\count($issues) < 100) {
                            $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => 'account_unlinked'];
                        }
                        continue;
                    }
                    if (null !== $previous) {
                        ++$duplicates;
                        continue;
                    }
                    if (null !== $account['import_from'] && $doc->date < $account['import_from']) {
                        ++$skipped;
                        ++$before_start;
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
                        $created += $result->created;
                        $duplicates += $result->skippedDuplicates;
                        $errors += $result->errors + $result->closedPeriod;
                        $closed_period += $result->closedPeriod;
                        foreach (['currency_mismatch' => $result->errors, 'closed_period' => $result->closedPeriod] as $code => $count) {
                            for ($i = 0; $i < $count && \count($issues) < 100; ++$i) {
                                $issues[] = ['part' => $part, 'document' => null, 'code' => $code];
                            }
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

        $targets = array_values(array_filter(array_column($accounts, 'money_account_id')));
        $opening = $this->cash->getOpeningBalancesUpToDate($company, new \DateTimeImmutable($header['period_from']), $targets);
        $closing = $this->cash->getClosingBalancesUpToDate($company, new \DateTimeImmutable($header['period_to']), $targets);
        $reconciliation = [];
        foreach ($accounts as $guid => $account) {
            $target = $account['money_account_id'];
            $reconciliation[$guid] = [
                'money_account_id' => $target,
                'opening' => $opening[$target] ?? null, 'closing' => $closing[$target] ?? null,
                'opening_delta' => isset($opening[$target]) ? bcsub($balances[$guid]['opening'], $opening[$target], 2) : null,
                'closing_delta' => isset($closing[$target]) ? bcsub($balances[$guid]['closing'], $closing[$target], 2) : null,
            ];
        }

        return compact('reconciliation', 'created', 'duplicates', 'errors', 'closed_period', 'skipped', 'before_start', 'unlinked', 'matched', 'issues');
    }

    /** @param array<string,mixed> $previous */
    private static function changed(array $previous, string $target, \stdClass $doc): bool
    {
        return $previous['money_account_id'] !== $target || $previous['occurred_at'] !== $doc->date
            || $previous['currency'] !== $doc->currency || $previous['direction'] !== strtoupper($doc->direction)
            || 0 !== bccomp($previous['amount'], $doc->amount, 2)
            || (!$previous['imported_description_overridden'] && self::purpose($previous['description']) !== self::purpose($doc->purpose ?? null));
    }

    private static function purpose(?string $value): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", (string) $value));
    }

    private function validText(mixed $value, int $limit): bool
    {
        return null === $value || (\is_string($value) && mb_strlen($value) <= $limit && !str_contains($value, "\0"));
    }

    private function valid(\stdClass $doc, string $organization, string $from, string $to): bool
    {
        $date = \is_string($doc->date ?? null) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $doc->date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $doc->date) : false;

        return false !== $date && $date->format('Y-m-d') === $doc->date && $doc->date >= $from && $doc->date <= $to
            && \is_string($doc->guid ?? null) && Uuid::isValid($doc->guid)
            && \is_string($doc->organization_guid ?? null) && strtolower($doc->organization_guid) === $organization
            && \in_array($doc->direction ?? null, ['inflow', 'outflow'], true)
            && \is_bool($doc->posted ?? null) && \is_bool($doc->deletion_mark ?? null)
            && (!isset($doc->bank_confirmed) || \is_bool($doc->bank_confirmed))
            && $this->validText($doc->purpose ?? null, 1024)
            && $this->validText($doc->counterparty->name ?? null, 255)
            && $this->validText($doc->counterparty->inn ?? null, 64)
            && (!isset($doc->currency) || \is_string($doc->currency))
            && \is_string($doc->amount ?? null) && preg_match('/^[0-9]{1,16}(?:\.[0-9]{1,2}0*)?$/D', $doc->amount)
            && bccomp($doc->amount, '0', 2) > 0;
    }
}
