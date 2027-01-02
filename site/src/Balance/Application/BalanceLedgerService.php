<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Security\BalanceAccess;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** All financial mutations serialize on the company's book and commit atomically. */
final readonly class BalanceLedgerService
{
    public const NEGATIVE_BALANCE = 'Операция создает отрицательный остаток счета';

    public function __construct(private Connection $connection, private BalanceAccess $access)
    {
    }

    public function configureBook(string $companyId, string $currency, string $startDate, string $actorId): void
    {
        $this->access->require($companyId, $actorId, 'manage');
        LedgerAmount::date($startDate);
        if (!Currencies::exists($currency)) {
            throw new BalanceLedgerException('Неизвестная валюта учета.');
        }
        $this->connection->transactional(function () use ($companyId, $currency, $startDate, $actorId): void {
            $this->access->lockForMutation($companyId, $actorId, 'manage');
            $now = $this->now();
            $this->connection->executeStatement('INSERT INTO balance_books (id, company_id, created_at, updated_at) VALUES (:id, :company, :now, :now) ON CONFLICT (company_id) DO NOTHING', ['id' => Uuid::uuid7()->toString(), 'company' => $companyId, 'now' => $now]);
            $book = $this->lockBook($companyId, $actorId, 'manage');
            if ($book['initialized']) {
                throw new BalanceLedgerException('После начала учета валюта и начальная дата неизменяемы.', 409);
            }
            if ($book['currency'] !== $currency && $this->connection->fetchOne('SELECT 1 FROM balance_operations WHERE company_id = :company LIMIT 1', ['company' => $companyId])) {
                throw new BalanceLedgerException('Удалите черновики перед изменением валюты учета.', 409);
            }
            $this->connection->update('balance_books', ['currency' => $currency, 'start_date' => $startDate, 'updated_at' => $now], ['company_id' => $companyId]);
            if ($currency !== ($book['currency'] ?? CashPreset::DEFAULT_CURRENCY)) {
                $this->releaseMoneyRules($companyId, $actorId, (string) $book['id']);
            }
            $this->audit($companyId, $actorId, 'book', (string) $book['id'], 'configure', ['currency' => $currency, 'startDate' => $startDate]);
        });
    }

    /**
     * Снимает денежные правила, которые поставил сам сервис при создании компании: в новой валюте их не видно,
     * но они занимали бы её счета баланса. Выбранное человеком не трогает.
     */
    private function releaseMoneyRules(string $companyId, string $actorId, string $bookId): void
    {
        $json = $this->connection->fetchOne('SELECT cash_settings FROM balance_books WHERE company_id=?', [$companyId]);
        $settings = $json ? json_decode($json, true, flags: \JSON_THROW_ON_ERROR) : [];
        $automatic = array_filter($settings['installed'] ?? [], static fn (string $key): bool => str_starts_with($key, 'money:'));
        $released = array_intersect_key($settings['rules'] ?? [], array_flip(array_intersect($automatic, $settings['presetKeys'] ?? [])));
        if ([] === $released) {
            return;
        }
        $settings['rules'] = array_diff_key($settings['rules'], $released);
        $settings['presetKeys'] = array_values(array_diff($settings['presetKeys'], array_keys($released)));
        ++$settings['revision'];
        $this->connection->update('balance_books', ['cash_settings' => json_encode($settings, \JSON_THROW_ON_ERROR)], ['company_id' => $companyId]);
        $this->audit($companyId, $actorId, 'book', $bookId, 'cash_settings', ['revision' => $settings['revision'], 'before' => ['rules' => $released], 'after' => ['rules' => []]]);
    }

    /** @param list<array{accountId: string, direction: string, amount: string}> $lines */
    public function saveDraft(string $companyId, string $actorId, string $requestKey, string $kind, string $date, string $reason, array $lines, ?string $id = null, ?int $version = null): string
    {
        return $this->connection->transactional(function () use ($companyId, $actorId, $requestKey, $kind, $date, $reason, $lines, $id, $version): string {
            $book = $this->lockBook($companyId, $actorId, 'prepare');

            return $this->writeDraft($companyId, $actorId, $book, $requestKey, $kind, $date, $reason, $lines, $id, $version);
        });
    }

    /**
     * @param list<array{accountId:string,direction:string,amount:string}> $lines
     *
     * @return array{id:string,error:?string}
     */
    public function saveAndPost(string $companyId, string $actorId, string $requestKey, string $kind, string $date, string $reason, array $lines, ?string $id, ?int $version, bool $confirmZeroOpening): array
    {
        return $this->connection->transactional(function () use ($companyId, $actorId, $requestKey, $kind, $date, $reason, $lines, $id, $version, $confirmZeroOpening): array {
            $book = $this->lockBook($companyId, $actorId, 'prepare');
            $this->access->require($companyId, $actorId, 'post');
            // Один и тот же запрос возвращает прежний результат, в том числе при отказе в проведении.
            $attempt = Uuid::uuid5($companyId, json_encode([$actorId, $id, $version, $requestKey, $kind, $date, $reason, $lines, $confirmZeroOpening], \JSON_THROW_ON_ERROR))->toString();
            $previous = $this->connection->fetchAssociative(<<<'SQL'
                SELECT o.id, e.changes->>'error' AS error
                FROM balance_audit_events e
                JOIN balance_operations o ON o.company_id=e.company_id AND o.id=(e.changes->>'documentId')::uuid
                WHERE e.company_id=? AND e.object_type='request' AND e.object_id=? AND e.action='save_and_post'
                    AND o.version=(e.changes->>'version')::int
                SQL, [$companyId, $attempt]);
            if ($previous) {
                return ['id' => $previous['id'], 'error' => $previous['error']];
            }
            if (null !== $id && 'posted' === $this->operation($companyId, $id)['status']) {
                throw new AccessDeniedException('Проведенный документ неизменяем.');
            }
            $saved = $this->writeDraft($companyId, $actorId, $book, $requestKey, $kind, $date, $reason, $lines, $id, $version);
            $expected = null === $id ? 1 : (int) $version + 1;
            $message = null;
            try {
                // Точка сохранения откатывает только проведение. Книга остаётся заблокированной до фиксации черновика.
                $this->connection->transactional(fn () => $this->postLocked($companyId, $actorId, $saved, $book, $expected, $confirmZeroOpening));
            } catch (BalanceLedgerException $error) {
                $message = $error->getMessage();
            }
            $this->audit($companyId, $actorId, 'request', $attempt, 'save_and_post', [
                'documentId' => $saved, 'version' => $this->operation($companyId, $saved)['version'], 'error' => $message,
            ]);

            return ['id' => $saved, 'error' => $message];
        });
    }

    public function post(string $companyId, string $actorId, string $id, int $expectedVersion, bool $confirmZeroOpening = false): void
    {
        $this->connection->transactional(function () use ($companyId, $actorId, $id, $expectedVersion, $confirmZeroOpening): void {
            $book = $this->lockBook($companyId, $actorId, 'post');
            $this->postLocked($companyId, $actorId, $id, $book, $expectedVersion, $confirmZeroOpening);
        });
    }

    public function reverse(string $companyId, string $actorId, string $id, string $date, string $reason, string $requestKey): string
    {
        return $this->connection->transactional(function () use ($companyId, $actorId, $id, $date, $reason, $requestKey): string {
            $book = $this->lockBook($companyId, $actorId, 'post');
            $original = $this->operation($companyId, $id);
            if (str_starts_with((string) $original['request_key'], 'cash:')) {
                throw new BalanceLedgerException('Измените исходную операцию ДДС вместо ручного сторно.');
            }
            if (str_starts_with((string) $original['request_key'], 'accrual:')) {
                throw new BalanceLedgerException('Измените исходный документ ОПиУ вместо ручного сторно.');
            }
            if ('posted' !== $original['status'] || 'opening' === $original['kind']) {
                throw new BalanceLedgerException('Сторно возможно только для проведенной операции, кроме начальных остатков.');
            }
            LedgerAmount::date($date);
            $existing = $this->connection->fetchAssociative('SELECT id, request_key, operation_date, reason FROM balance_operations WHERE company_id = :company AND original_operation_id = :id', ['company' => $companyId, 'id' => $id]);
            if (false !== $existing) {
                if ($existing['request_key'] !== $requestKey || $existing['operation_date'] !== $date || $existing['reason'] !== $reason) {
                    throw new BalanceLedgerException('Документ уже сторнирован другим запросом или с другими данными.', 409);
                }

                return (string) $existing['id'];
            }
            if ($date < $original['operation_date']) {
                throw new BalanceLedgerException('Дата сторно не может предшествовать исходной операции.');
            }
            $lines = $this->reversalLines($companyId, $id, (string) $book['currency']);
            $reversalId = $this->writeDraft($companyId, $actorId, $book, $requestKey, 'reversal', $date, $reason, $lines, originalId: $id);
            $this->postLocked($companyId, $actorId, $reversalId, $book, 1);

            return $reversalId;
        });
    }

    /**
     * Источник и проводка меняются в одной транзакции. Пустой набор строк отменяет проводку.
     *
     * @param list<array{accountId: string, direction: string, amount: string}> $lines
     */
    public function replaceCashPosting(string $companyId, string $actorId, ?string $previousId, string $date, string $reason, string $requestKey, array $lines, string $origin = 'cash'): ?string
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Проводка ДДС требует транзакции источника.');
        }
        if ('' === trim($requestKey) || strlen($requestKey) > 115) {
            throw new BalanceLedgerException('Некорректный ключ проводки ДДС.');
        }

        return $this->connection->transactional(function () use ($companyId, $actorId, $previousId, $date, $reason, $requestKey, $lines, $origin): ?string {
            $this->lockCashOwner($companyId, $actorId);
            $book = $this->bookForUpdate($companyId);
            $this->lockCashOwner($companyId, $actorId);

            $postKey = $origin.':'.$requestKey.':post';
            $reverseKey = $origin.':'.$requestKey.':reverse';
            $hash = hash('sha256', json_encode([$previousId, $date, $reason, $lines], \JSON_THROW_ON_ERROR));
            $existing = $this->connection->fetchAllAssociativeIndexed('SELECT request_key, id, status, request_hash FROM balance_operations WHERE company_id = ? AND request_key IN (?, ?)', [$companyId, $postKey, $reverseKey]);
            if ([] !== $existing) {
                foreach ($existing as $document) {
                    if ('posted' !== $document['status'] || $hash !== $document['request_hash']) {
                        throw new BalanceLedgerException('Ключ проводки ДДС уже занят другим документом.', 409);
                    }
                }

                return isset($existing[$postKey]) ? (string) $existing[$postKey]['id'] : null;
            }
            $from = $date;
            if (null !== $previousId) {
                $original = $this->operation($companyId, $previousId);
                if ('posted' !== $original['status'] || 'operation' !== $original['kind'] || !str_starts_with((string) $original['request_key'], $origin.':')) {
                    throw new BalanceLedgerException('Не найдена проведённая операция источника.');
                }
                if ($this->connection->fetchOne('SELECT 1 FROM balance_operations WHERE company_id = ? AND original_operation_id = ?', [$companyId, $previousId])) {
                    throw new BalanceLedgerException('Проводка ДДС уже сторнирована.', 409);
                }
                $reversed = $this->reversalLines($companyId, $previousId, (string) $book['currency']);
                $reversalId = $this->writeDraft($companyId, $actorId, $book, $reverseKey, 'reversal', (string) $original['operation_date'], $reason, $reversed, originalId: $previousId, requestHash: $hash, cash: true);
                // Общие счета проверяем после замены, начиная с более ранней из двух дат.
                // Счета только из сторно и отмену без замены проверяем сразу.
                $from = min($date, (string) $original['operation_date']);
                $this->postLocked($companyId, $actorId, $reversalId, $book, 1, deferredAccounts: array_column($lines, 'accountId'));
                $book = $this->bookForUpdate($companyId);
            }
            if ([] === $lines) {
                return null;
            }
            $id = $this->writeDraft($companyId, $actorId, $book, $postKey, 'operation', $date, $reason, $lines, requestHash: $hash, cash: true);
            $this->postLocked($companyId, $actorId, $id, $book, 1, checkFrom: $from);

            return $id;
        });
    }

    private function lockCashOwner(string $companyId, string $actorId): void
    {
        foreach (['manage', 'prepare', 'post'] as $permission) {
            $this->access->lockForDelegatedMutation($companyId, $actorId, $permission);
        }
    }

    /** @return list<array{accountId: string, direction: string, amount: string}> */
    private function reversalLines(string $companyId, string $id, string $currency): array
    {
        $lines = [];
        foreach ($this->lines($companyId, $id) as $line) {
            $lines[] = ['accountId' => (string) $line['account_id'], 'direction' => 'increase' === $line['direction'] ? 'decrease' : 'increase', 'amount' => Money::fromMinor((int) $line['amount'], $currency)->toDecimalString()];
        }

        return $lines;
    }

    public function deleteDraft(string $companyId, string $actorId, string $id, int $version): void
    {
        $this->connection->transactional(function () use ($companyId, $actorId, $id, $version): void {
            $this->lockBook($companyId, $actorId, 'prepare');
            $document = $this->operation($companyId, $id);
            $this->assertDraftVersion($document, $version);
            $this->audit($companyId, $actorId, 'operation', $id, 'delete_draft', $document);
            $this->audit($companyId, $actorId, 'request', Uuid::uuid5($companyId, (string) $document['request_key'])->toString(), 'draft_deleted', ['documentId' => $id, 'requestKey' => $document['request_key'], 'requestHash' => $document['request_hash']]);
            $this->connection->delete('balance_operation_lines', ['company_id' => $companyId, 'operation_id' => $id]);
            $this->connection->delete('balance_operations', ['company_id' => $companyId, 'id' => $id]);
        });
    }

    /** Explicit owner recovery; normal posting never silently rebuilds the journal. */
    public function rebuildCurrentStates(string $companyId, string $actorId, string $reason): int
    {
        if ('' === trim($reason)) {
            throw new BalanceLedgerException('Укажите основание восстановления остатков.');
        }

        return $this->connection->transactional(function () use ($companyId, $actorId, $reason): int {
            $book = $this->lockBook($companyId, $actorId, 'manage');
            $this->assertRebuildHistory($companyId, (bool) $book['initialized']);
            $totals = $this->connection->fetchAllAssociative("SELECT a.id, COALESCE(SUM(CASE WHEN l.direction = 'increase' THEN l.amount::numeric ELSE -l.amount::numeric END), 0)::text AS balance FROM balance_accounts a LEFT JOIN (balance_operation_lines l JOIN balance_operations o ON o.id = l.operation_id AND o.company_id = l.company_id AND o.status = 'posted') ON l.account_id = a.id AND l.company_id = a.company_id WHERE a.company_id = :company GROUP BY a.id", ['company' => $companyId]);
            $version = (int) $book['version'] + 1;
            foreach ($totals as $row) {
                $this->storeAccountState($companyId, (string) $row['id'], (string) $row['balance'], $version);
            }
            $mismatch = $this->connection->fetchOne("SELECT 1 FROM balance_accounts a LEFT JOIN balance_account_states s ON s.account_id = a.id AND s.company_id = a.company_id LEFT JOIN (SELECT l.account_id, SUM(CASE WHEN l.direction = 'increase' THEN l.amount::numeric ELSE -l.amount::numeric END) AS balance FROM balance_operation_lines l JOIN balance_operations o ON o.id = l.operation_id AND o.company_id = l.company_id WHERE l.company_id = :company AND o.status = 'posted' GROUP BY l.account_id) t ON t.account_id = a.id WHERE a.company_id = :company AND (s.id IS NULL OR s.balance <> COALESCE(t.balance, 0)) LIMIT 1", ['company' => $companyId]);
            if (false !== $mismatch) {
                throw new BalanceLedgerException('Сверка восстановленных остатков не пройдена.', 409);
            }
            $this->connection->update('balance_books', ['version' => $version, 'updated_at' => $this->now()], ['company_id' => $companyId]);
            $this->audit($companyId, $actorId, 'book', (string) $book['id'], 'states_rebuilt', ['accounts' => count($totals), 'reason' => trim($reason)]);

            return count($totals);
        });
    }

    private function assertRebuildHistory(string $companyId, bool $initialized): void
    {
        $openings = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM balance_operations WHERE company_id = :company AND kind = 'opening' AND status = 'posted'", ['company' => $companyId]);
        if (($initialized && 1 !== $openings) || (!$initialized && $this->connection->fetchOne("SELECT 1 FROM balance_operations WHERE company_id = :company AND status = 'posted' LIMIT 1", ['company' => $companyId]))) {
            throw new BalanceLedgerException('Состояние начала учета не соответствует журналу.', 409);
        }
        $invalid = $this->connection->fetchOne(<<<'SQL'
WITH RECURSIVE ancestry AS (
    SELECT a.id AS account_id, c.id AS article_id, c.parent_id
    FROM balance_accounts a JOIN balance_articles c ON c.id = a.article_id AND c.company_id = a.company_id
    WHERE a.company_id = :company
    UNION ALL
    SELECT h.account_id, c.id, c.parent_id FROM ancestry h
    JOIN balance_articles c ON c.id = h.parent_id AND c.company_id = :company
), memberships AS (
    SELECT account_id, 'article:' || article_id::text AS target, TRUE AS allow_negative FROM ancestry
    UNION ALL
    SELECT a.id, 'account:' || a.id::text, a.allow_negative FROM balance_accounts a WHERE a.company_id = :company
    UNION ALL
    SELECT a.id, 'side:' || c.type, TRUE FROM balance_accounts a
    JOIN balance_articles c ON c.id = a.article_id AND c.company_id = a.company_id WHERE a.company_id = :company
), changes AS (
    SELECT m.target, m.allow_negative, o.id, o.kind, o.operation_date, o.posting_sequence, o.request_key, o.request_hash,
        SUM(CASE WHEN l.direction = 'increase' THEN l.amount::numeric ELSE -l.amount::numeric END) AS delta
    FROM balance_operations o JOIN balance_operation_lines l ON l.operation_id = o.id AND l.company_id = o.company_id
    JOIN memberships m ON m.account_id = l.account_id WHERE o.company_id = :company AND o.status = 'posted'
    GROUP BY m.target, m.allow_negative, o.id
), running AS (
    SELECT allow_negative OR COALESCE(request_key ~ '^(cash|accrual):.*:reverse$' AND LEAD(request_key) OVER w = left(request_key, -8) || ':post' AND LEAD(request_hash) OVER w = request_hash AND LEAD(posting_sequence) OVER w = posting_sequence + 1, FALSE) AS allow_negative,
        SUM(delta) OVER(PARTITION BY target ORDER BY CASE WHEN kind = 'opening' THEN 0 ELSE 1 END, operation_date, posting_sequence ROWS UNBOUNDED PRECEDING) AS balance FROM changes
    WINDOW w AS (PARTITION BY target, operation_date ORDER BY posting_sequence)
)
SELECT EXISTS(SELECT 1 FROM running WHERE balance > CAST(:maximum AS numeric) OR balance < CAST(:minimum AS numeric) OR (NOT allow_negative AND balance < 0))
OR EXISTS(
    SELECT o.id FROM balance_operations o
    JOIN balance_operation_lines l ON l.operation_id = o.id AND l.company_id = o.company_id
    JOIN balance_accounts a ON a.id = l.account_id AND a.company_id = l.company_id
    JOIN balance_articles c ON c.id = a.article_id AND c.company_id = a.company_id
    WHERE o.company_id = :company AND o.status = 'posted' GROUP BY o.id
    HAVING SUM((CASE WHEN c.type = 'asset' THEN 1 ELSE -1 END) * (CASE WHEN l.direction = 'increase' THEN l.amount::numeric ELSE -l.amount::numeric END)) <> 0
)
SQL, ['company' => $companyId, 'maximum' => (string) \PHP_INT_MAX, 'minimum' => (string) \PHP_INT_MIN]);
        if ($invalid) {
            throw new BalanceLedgerException('Журнал не прошел проверку равенства сторон, диапазона или отрицательных остатков. Восстановление отменено.', 409);
        }
    }

    /** @param list<array{accountId: string, direction: string, amount: string}> $otherLines */
    public function prepareTargetCorrection(string $companyId, string $actorId, string $requestKey, string $accountId, string $date, string $target, string $reason, int $journalVersion, array $otherLines, ?string $id = null, ?int $version = null): string
    {
        return $this->connection->transactional(function () use ($companyId, $actorId, $requestKey, $accountId, $date, $target, $reason, $journalVersion, $otherLines, $id, $version): string {
            $book = $this->lockBook($companyId, $actorId, 'prepare');

            return $this->targetDraftLocked($companyId, $actorId, $book, $requestKey, $accountId, $date, $target, $reason, $journalVersion, $otherLines, $id, $version);
        });
    }

    /** @param list<array{accountId: string, direction: string, amount: string}> $otherLines */
    public function postTargetCorrection(string $companyId, string $actorId, string $requestKey, string $accountId, string $date, string $target, string $reason, int $journalVersion, array $otherLines, ?string $id = null, ?int $version = null): string
    {
        return $this->connection->transactional(function () use ($companyId, $actorId, $requestKey, $accountId, $date, $target, $reason, $journalVersion, $otherLines, $id, $version): string {
            $book = $this->lockBook($companyId, $actorId, 'post');
            $this->access->require($companyId, $actorId, 'prepare');
            $id = $this->targetDraftLocked($companyId, $actorId, $book, $requestKey, $accountId, $date, $target, $reason, $journalVersion, $otherLines, $id, $version, true);
            $this->postLocked($companyId, $actorId, $id, $book, ($version ?? 0) + 1);

            return $id;
        });
    }

    /**
     * Установить остаток счёта на дату из фонового источника (остатки складов и т. п.) от имени автора без HTTP-сессии.
     * Разница проводится корректировкой со вторым, корреспондирующим счётом. Повтор с тем же ключом возвращает
     * исходный документ; совпавший остаток не проводится (null).
     */
    public function postDelegatedTargetBalance(string $companyId, string $actorId, string $accountId, string $counterAccountId, string $date, string $targetMinor, string $currency, string $reason, string $requestKey): ?string
    {
        if (1 !== preg_match('/^-?(?:0|[1-9]\d{0,18})$/D', $targetMinor)) {
            throw new BalanceLedgerException('Некорректная сумма остатка.');
        }

        return $this->connection->transactional(function () use ($companyId, $actorId, $accountId, $counterAccountId, $date, $targetMinor, $currency, $reason, $requestKey): ?string {
            $this->access->lockForDelegatedMutation($companyId, $actorId, 'post');
            $this->access->lockForDelegatedMutation($companyId, $actorId, 'prepare');
            $book = $this->bookForUpdate($companyId);
            if (!$book['initialized']) {
                throw new BalanceLedgerException('Сначала проведите начальные остатки.');
            }
            // Повторно под книгой: отзыв права, закоммиченный пока воркер ждал FOR UPDATE, должен остановить проводку.
            if (!$this->access->allowsDelegatedPosting($companyId, $actorId)) {
                throw new AccessDeniedException('Недостаточно прав для учета баланса.');
            }
            if ((string) $book['currency'] !== $currency) {
                throw new BalanceLedgerException(sprintf('Валюта Баланса %s не совпадает с валютой источника %s.', (string) $book['currency'], $currency));
            }
            // Повтор: ключ уже дал проведённую корректировку → тот же документ. Черновик или документ другого
            // вида под этим ключом не проводится от имени автора интеграции.
            $existing = $this->connection->fetchAssociative('SELECT id, status, kind FROM balance_operations WHERE company_id = :company AND request_key = :key', ['company' => $companyId, 'key' => $requestKey]);
            if (false !== $existing) {
                if ('posted' !== $existing['status'] || 'correction' !== $existing['kind']) {
                    throw new BalanceLedgerException('Ключ запроса занят другим документом.');
                }

                return (string) $existing['id'];
            }
            if ($accountId === $counterAccountId) {
                throw new BalanceLedgerException('Корреспондирующий счет должен отличаться от целевого.');
            }
            $account = $this->account($companyId, $accountId);
            $counter = $this->account($companyId, $counterAccountId);
            if ('asset' !== $account['type']) {
                throw new BalanceLedgerException('Остаток из источника устанавливается только на счёт актива.');
            }
            // Те же проверки, что при проведении, — до раннего выхода Δ = 0, чтобы «не изменилось» не скрывало пропуск.
            LedgerAmount::date($date);
            foreach ([$account, $counter] as $checked) {
                if ($checked['is_archived'] || $checked['article_archived']) {
                    throw new BalanceLedgerException(sprintf('Счет «%s» в архиве.', (string) $checked['name']));
                }
            }
            if ($date > (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d') || $date < $book['start_date']) {
                throw new BalanceLedgerException('Дата проведения должна быть между началом учета и сегодняшним днем.');
            }
            if ($this->connection->fetchOne('SELECT 1 FROM balance_periods WHERE company_id = :company AND month = :month AND is_closed = TRUE', ['company' => $companyId, 'month' => substr($date, 0, 7).'-01'])) {
                throw new BalanceLedgerException('Период закрыт. Проведите корректировку в открытом периоде.', 409);
            }
            $current = (string) $this->connection->fetchOne("SELECT COALESCE(SUM(CASE WHEN l.direction = 'increase' THEN l.amount ELSE -l.amount END), 0) FROM balance_operation_lines l JOIN balance_operations o ON o.id = l.operation_id AND o.company_id = l.company_id WHERE l.company_id = :company AND l.account_id = :account AND o.status = 'posted' AND o.operation_date <= :date", ['company' => $companyId, 'account' => $accountId, 'date' => $date]);
            $delta = bcsub($targetMinor, $current, 0);
            if ('0' === $delta) {
                return null;
            }
            // Стороны равны: целевой счёт меняется на Δ; тот же знак стороны у корр. счёта — обратное направление.
            $targetIncreases = !str_starts_with($delta, '-');
            $counterIncreases = $account['type'] === $counter['type'] ? !$targetIncreases : $targetIncreases;
            $counterLine = ['accountId' => $counterAccountId, 'direction' => $counterIncreases ? 'increase' : 'decrease', 'amount' => LedgerAmount::decimal(ltrim($delta, '-'), $currency)];
            $target = (str_starts_with($targetMinor, '-') ? '-' : '').LedgerAmount::decimal(ltrim($targetMinor, '-'), $currency);
            $id = $this->targetDraftLocked($companyId, $actorId, $book, $requestKey, $accountId, $date, $target, $reason, (int) $book['version'], [$counterLine]);
            $this->postLocked($companyId, $actorId, $id, $book, 1);

            return $id;
        });
    }

    /**
     * @param array<string, mixed> $book
     * @param list<array{accountId: string, direction: string, amount: string}> $otherLines
     */
    private function targetDraftLocked(string $companyId, string $actorId, array $book, string $requestKey, string $accountId, string $date, string $target, string $reason, int $journalVersion, array $otherLines, ?string $id = null, ?int $version = null, bool $post = false): string
    {
        $this->account($companyId, $accountId);
        LedgerAmount::date($date);
        $targetMinor = $this->signedMinor($target, (string) $book['currency']);
        usort($otherLines, static fn (array $a, array $b): int => strcmp($a['accountId'], $b['accountId']));
        $hash = hash('sha256', json_encode([$accountId, $date, $targetMinor, $reason, $journalVersion, $otherLines], \JSON_THROW_ON_ERROR));
        $revision = null;
        if (null !== $id) {
            $document = $this->operation($companyId, $id);
            $last = $this->connection->fetchOne("SELECT changes FROM balance_audit_events WHERE company_id=? AND object_type='operation' AND object_id=? AND action='target_prepared' ORDER BY created_at DESC,id DESC LIMIT 1", [$companyId, $id]);
            $previous = $last ? json_decode($last, true, flags: \JSON_THROW_ON_ERROR) : [];
            if (($previous['accountId'] ?? null) !== $accountId) {
                throw new BalanceLedgerException('Корректировка этого счёта не найдена.', 404);
            }
            $revision = hash('sha256', json_encode([$requestKey, $hash, $version, $post], \JSON_THROW_ON_ERROR));
            if (($previous['revision'] ?? null) === $revision && (int) $document['version'] === $version + ($post ? 2 : 1)) {
                return $id;
            }
            $this->assertDraftVersion($document, $version);
        } else {
            $existing = $this->connection->fetchAssociative('SELECT id, request_hash FROM balance_operations WHERE company_id = :company AND request_key = :key', ['company' => $companyId, 'key' => $requestKey]);
            if (false !== $existing) {
                if ($existing['request_hash'] !== $hash) {
                    throw new BalanceLedgerException('Ключ запроса уже использован с другими данными.', 409);
                }

                return (string) $existing['id'];
            }
        }
        if ((int) $book['version'] !== $journalVersion) {
            throw new BalanceLedgerException('Остатки изменились. Обновите расчет корректировки.', 409);
        }
        if (!$book['initialized'] || $date < $book['start_date'] || $date > CashPostingSettings::today() || $this->connection->fetchOne('SELECT 1 FROM balance_periods WHERE company_id=? AND month=? AND is_closed', [$companyId, substr($date, 0, 7).'-01'])) {
            throw new \App\Balance\Exception\BalanceFieldsException(['date' => 'Выберите дату в открытом периоде от начала учёта до сегодня.']);
        }
        $current = $this->connection->fetchOne("SELECT COALESCE(SUM(CASE WHEN l.direction = 'increase' THEN l.amount ELSE -l.amount END), 0) FROM balance_operation_lines l JOIN balance_operations o ON o.id = l.operation_id AND o.company_id = l.company_id WHERE l.company_id = :company AND l.account_id = :account AND o.status = 'posted' AND o.operation_date <= :date", ['company' => $companyId, 'account' => $accountId, 'date' => $date]);
        $delta = bcsub($targetMinor, (string) $current, 0);
        LedgerAmount::assertRange(ltrim($delta, '-'));
        if ('0' === $delta) {
            throw new BalanceLedgerException('Указанный остаток уже установлен.');
        }
        $otherLines[] = ['accountId' => $accountId, 'direction' => str_starts_with($delta, '-') ? 'decrease' : 'increase', 'amount' => Money::fromMinor((int) ltrim($delta, '-'), (string) $book['currency'])->toDecimalString()];
        $id = $this->writeDraft($companyId, $actorId, $book, $requestKey, 'correction', $date, $reason, $otherLines, $id, $version, requestHash: $hash);
        $this->audit($companyId, $actorId, 'operation', $id, 'target_prepared', ['accountId' => $accountId, 'date' => $date, 'target' => $targetMinor, 'delta' => $delta, 'journalVersion' => $journalVersion] + (null === $revision ? [] : ['revision' => $revision]));

        return $id;
    }

    /** @return array<string, mixed> */
    private function lockBook(string $companyId, string $actorId, string $permission): array
    {
        // Company membership/financial rights serialize before the book lock.
        $this->access->lockForMutation($companyId, $actorId, $permission);
        $book = $this->bookForUpdate($companyId);
        $this->access->require($companyId, $actorId, $permission);

        return $book;
    }

    /** @return array<string, mixed> */
    private function bookForUpdate(string $companyId): array
    {
        $book = $this->connection->fetchAssociative('SELECT id, currency, start_date, initialized, version, next_document_number, next_posting_sequence FROM balance_books WHERE company_id = :company FOR UPDATE', ['company' => $companyId]);
        if (false === $book) {
            throw new BalanceLedgerException('Сначала настройте учет баланса.');
        }

        return $book;
    }

    /**
     * @param array<string, mixed> $book
     * @param list<array{accountId: string, direction: string, amount: string}> $lines
     */
    private function writeDraft(string $companyId, string $actorId, array $book, string $requestKey, string $kind, string $date, string $reason, array $lines, ?string $id = null, ?int $version = null, ?string $originalId = null, ?string $requestHash = null, bool $cash = false): string
    {
        if (!$cash && (str_starts_with($requestKey, 'cash:') || str_starts_with($requestKey, 'accrual:'))) {
            throw new BalanceLedgerException('Ключ зарезервирован для автоматических проводок.');
        }
        LedgerAmount::date($date);
        if (null === $book['currency'] || null === $book['start_date']) {
            throw new BalanceLedgerException('Сначала задайте валюту и дату начала учета.');
        }
        if (!in_array($kind, ['opening', 'operation', 'correction', 'reversal'], true) || ('reversal' === $kind && null === $originalId)) {
            throw new BalanceLedgerException('Недопустимый вид документа.');
        }
        if ('' === trim($requestKey) || strlen($requestKey) > 128) {
            throw new BalanceLedgerException('Укажите ключ запроса длиной до 128 символов.');
        }
        if (null === $id && $this->connection->fetchOne("SELECT 1 FROM balance_audit_events WHERE company_id = :company AND object_type = 'request' AND object_id = :request AND action = 'draft_deleted' LIMIT 1", ['company' => $companyId, 'request' => Uuid::uuid5($companyId, $requestKey)->toString()])) {
            throw new BalanceLedgerException('Документ этого запроса удален. Для нового документа используйте новый ключ запроса.', 409);
        }
        $normalized = [];
        $seen = [];
        foreach ($lines as $line) {
            if (!Uuid::isValid($line['accountId']) || !in_array($line['direction'], ['increase', 'decrease'], true) || isset($seen[$line['accountId']])) {
                throw new BalanceLedgerException('Укажите различные счета и корректное направление изменения.');
            }
            $this->account($companyId, $line['accountId']);
            $seen[$line['accountId']] = true;
            $normalized[] = ['accountId' => $line['accountId'], 'direction' => $line['direction'], 'amount' => LedgerAmount::minor($line['amount'], (string) $book['currency'])];
        }
        usort($normalized, static fn (array $a, array $b): int => strcmp($a['accountId'], $b['accountId']));
        $hash = $requestHash ?? hash('sha256', json_encode([$kind, $date, $reason, $normalized, $originalId], \JSON_THROW_ON_ERROR));
        if (null === $id) {
            $existing = $this->connection->fetchAssociative('SELECT id, request_hash FROM balance_operations WHERE company_id = :company AND request_key = :key', ['company' => $companyId, 'key' => $requestKey]);
            if (false !== $existing) {
                if ($existing['request_hash'] !== $hash) {
                    throw new BalanceLedgerException('Ключ запроса уже использован с другими данными.', 409);
                }

                return (string) $existing['id'];
            }
            if ('opening' === $kind && $this->connection->fetchOne("SELECT 1 FROM balance_operations WHERE company_id = :company AND kind = 'opening'", ['company' => $companyId])) {
                throw new BalanceLedgerException('Документ начальных остатков уже существует.', 409);
            }
            $id = Uuid::uuid7()->toString();
            $this->connection->insert('balance_operations', ['id' => $id, 'company_id' => $companyId, 'number' => $book['next_document_number'], 'kind' => $kind, 'operation_date' => $date, 'status' => 'draft', 'reason' => $reason, 'author_id' => $actorId, 'original_operation_id' => $originalId, 'request_key' => $requestKey, 'request_hash' => $hash, 'version' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
            $this->connection->executeStatement('UPDATE balance_books SET next_document_number = next_document_number + 1 WHERE company_id = :company', ['company' => $companyId]);
            $action = 'create_draft';
        } else {
            $old = $this->operation($companyId, $id);
            $this->assertDraftVersion($old, $version);
            if ($old['kind'] !== $kind) {
                throw new BalanceLedgerException('Вид документа нельзя изменять.');
            }
            $this->connection->update('balance_operations', ['operation_date' => $date, 'reason' => $reason, 'version' => (int) $old['version'] + 1, 'updated_at' => $this->now()], ['company_id' => $companyId, 'id' => $id]);
            $this->connection->delete('balance_operation_lines', ['company_id' => $companyId, 'operation_id' => $id]);
            $action = 'update_draft';
        }
        foreach ($normalized as $line) {
            $this->connection->insert('balance_operation_lines', ['id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'operation_id' => $id, 'account_id' => $line['accountId'], 'direction' => $line['direction'], 'amount' => $line['amount']]);
        }
        $this->rememberDocumentReferences($companyId, $actorId, $id, array_keys($seen));
        $this->audit($companyId, $actorId, 'operation', $id, $action, ['date' => $date, 'reason' => $reason, 'lines' => $normalized]);

        return $id;
    }

    /** @param list<string> $accountIds */
    private function rememberDocumentReferences(string $companyId, string $actorId, string $documentId, array $accountIds): void
    {
        if ([] === $accountIds) {
            return;
        }
        // One durable marker per object; draft removal must not erase past use.
        // Company/book locking serializes this check-and-insert with deletion.
        $objects = $this->connection->fetchAllAssociative(<<<'SQL'
WITH RECURSIVE articles AS (
    SELECT c.id, c.parent_id FROM balance_articles c
    JOIN balance_accounts a ON a.article_id = c.id AND a.company_id = c.company_id
    WHERE a.company_id = :company AND a.id IN (:accounts)
    UNION
    SELECT c.id, c.parent_id FROM balance_articles c JOIN articles p ON c.id = p.parent_id
    WHERE c.company_id = :company
), objects AS (
    SELECT 'article' AS object_type, id AS object_id FROM articles
    UNION ALL
    SELECT 'account', id FROM balance_accounts WHERE company_id = :company AND id IN (:accounts)
)
SELECT o.object_type, o.object_id FROM objects o
WHERE NOT EXISTS (
    SELECT 1 FROM balance_audit_events e WHERE e.company_id = :company
    AND e.object_type = o.object_type AND e.object_id = o.object_id AND e.action = 'document_referenced'
)
SQL, ['company' => $companyId, 'accounts' => $accountIds], ['accounts' => \Doctrine\DBAL\ArrayParameterType::STRING]);
        foreach ($objects as $object) {
            $this->audit($companyId, $actorId, (string) $object['object_type'], (string) $object['object_id'], 'document_referenced', ['documentId' => $documentId]);
        }
    }

    /**
     * @param array<string, mixed> $book
     * @param list<string> $deferredAccounts
     */
    private function postLocked(string $companyId, string $actorId, string $id, array $book, int $expectedVersion, bool $confirmZeroOpening = false, array $deferredAccounts = [], ?string $checkFrom = null): void
    {
        $operation = $this->operation($companyId, $id);
        if ('posted' === $operation['status']) {
            return;
        }
        $this->assertDraftVersion($operation, $expectedVersion);
        $date = (string) $operation['operation_date'];
        if ($date > (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d') || $date < $book['start_date']) {
            throw new BalanceLedgerException('Дата проведения должна быть между началом учета и сегодняшним днем.');
        }
        if ($this->connection->fetchOne('SELECT 1 FROM balance_periods WHERE company_id = :company AND month = :month AND is_closed = TRUE', ['company' => $companyId, 'month' => substr($date, 0, 7).'-01'])) {
            throw new BalanceLedgerException('Период закрыт. Проведите корректировку в открытом периоде.', 409);
        }
        if ('' === trim((string) $operation['reason'])) {
            throw new BalanceLedgerException('Укажите основание операции.');
        }
        if ('opening' === $operation['kind']) {
            if ($book['initialized'] || $date !== $book['start_date']) {
                throw new BalanceLedgerException('Начальные остатки проводятся один раз на дату начала учета.');
            }
        } elseif (!$book['initialized']) {
            throw new BalanceLedgerException('Сначала проведите начальные остатки.');
        }
        $lines = $this->lines($companyId, $id);
        if ('opening' === $operation['kind'] && [] === $lines && !$confirmZeroOpening) {
            throw new BalanceLedgerException('Подтвердите начало учета с нулевыми остатками.');
        }
        if ('opening' !== $operation['kind'] && count($lines) < 2) {
            throw new BalanceLedgerException('Для операции нужны минимум два различных счета.');
        }
        $assets = '0';
        $passive = '0';
        foreach ($lines as $line) {
            $account = $this->account($companyId, (string) $line['account_id']);
            if ($account['is_archived'] || $account['article_archived']) {
                throw new BalanceLedgerException('Верните архивный счет и статью в активное состояние.');
            }
            $delta = 'increase' === $line['direction'] ? (string) $line['amount'] : '-'.$line['amount'];
            if ('asset' === $account['type']) {
                $assets = bcadd($assets, $delta, 0);
            } else {
                $passive = bcadd($passive, $delta, 0);
            }
        }
        if (0 !== bccomp($assets, $passive, 0)) {
            $currency = (string) $book['currency'];
            // Разница двух допустимых сумм может не поместиться в int.
            $digits = Currencies::getFractionDigits($currency);
            $scale = bcpow('10', (string) $digits, 0);
            $format = static fn (string $minor): string => str_replace('.', ',', bcdiv($minor, $scale, $digits)).' '.$currency;
            $difference = ltrim(bcsub($assets, $passive, 0), '-');
            throw new BalanceLedgerException(sprintf('Изменения актива и пассива должны быть равны. Активы %s, пассивы %s. Разница %s.', $format($assets), $format($passive), $format($difference)));
        }
        $targetJson = $this->connection->fetchOne("SELECT changes FROM balance_audit_events WHERE company_id = :company AND object_id = :id AND action = 'target_prepared' ORDER BY created_at DESC, id DESC LIMIT 1", ['company' => $companyId, 'id' => $id]);
        if (false !== $targetJson) {
            $target = json_decode((string) $targetJson, true, flags: \JSON_THROW_ON_ERROR);
            if ((int) $target['journalVersion'] !== (int) $book['version']) {
                throw new BalanceLedgerException('Остатки изменились. Обновите расчет корректировки.', 409);
            }
            $targetLine = array_values(array_filter($lines, static fn (array $line): bool => $line['account_id'] === $target['accountId']));
            $actualDelta = [] !== $targetLine ? ('increase' === $targetLine[0]['direction'] ? '' : '-').$targetLine[0]['amount'] : null;
            if ($date !== $target['date'] || $actualDelta !== $target['delta']) {
                throw new BalanceLedgerException('Дата или сумма целевого счета изменена. Обновите расчет корректировки.', 409);
            }
        }
        $sequence = (string) $book['next_posting_sequence'];
        $version = (int) $book['version'] + 1;
        $this->connection->update('balance_operations', ['status' => 'posted', 'posted_by' => $actorId, 'posted_at' => $this->now(), 'posting_sequence' => $sequence, 'updated_at' => $this->now(), 'version' => (int) $operation['version'] + 1], ['company_id' => $companyId, 'id' => $id]);
        $this->assertAggregateRanges($companyId, $id, $date);
        foreach ($lines as $line) {
            $delta = 'increase' === $line['direction'] ? (string) $line['amount'] : '-'.$line['amount'];
            $accountId = (string) $line['account_id'];
            $this->updateAccountState($companyId, $accountId, $delta, $checkFrom ?? $date, $version, $sequence, in_array($accountId, $deferredAccounts, true));
        }
        $this->connection->executeStatement('UPDATE balance_books SET initialized = TRUE, next_posting_sequence = next_posting_sequence + 1, version = :version, updated_at = :now WHERE company_id = :company', ['company' => $companyId, 'version' => $version, 'now' => $this->now()]);
        $this->audit($companyId, $actorId, 'operation', $id, 'post', ['sequence' => $sequence]);
    }

    /** Validate only changed aggregates and the suffix after the insertion date. */
    private function assertAggregateRanges(string $companyId, string $operationId, string $date): void
    {
        $overflow = $this->connection->fetchOne(<<<'SQL'
WITH RECURSIVE ancestry AS (
    SELECT a.id AS account_id, c.id AS article_id, c.parent_id, c.type
    FROM balance_accounts a JOIN balance_articles c ON c.id = a.article_id AND c.company_id = a.company_id
    WHERE a.company_id = :company
    UNION ALL
    SELECT h.account_id, c.id, c.parent_id, c.type
    FROM ancestry h JOIN balance_articles c ON c.id = h.parent_id AND c.company_id = :company
), memberships AS MATERIALIZED (
    SELECT account_id, 'article:' || article_id::text AS target FROM ancestry
    UNION
    SELECT account_id, 'side:' || type AS target FROM ancestry
), targets AS MATERIALIZED (
    SELECT m.target, SUM(CASE WHEN l.direction = 'increase' THEN l.amount::numeric ELSE -l.amount::numeric END) AS delta
    FROM balance_operation_lines l JOIN memberships m ON m.account_id = l.account_id
    WHERE l.company_id = :company AND l.operation_id = :operation
    GROUP BY m.target
    HAVING SUM(CASE WHEN l.direction = 'increase' THEN l.amount::numeric ELSE -l.amount::numeric END) <> 0
), current_totals AS (
    SELECT t.target, COALESCE(SUM(s.balance::numeric), 0) + t.delta AS balance
    FROM targets t JOIN memberships m ON m.target = t.target
    LEFT JOIN balance_account_states s ON s.account_id = m.account_id AND s.company_id = :company
    GROUP BY t.target, t.delta
), future_changes AS (
    SELECT m.target, o.id, o.operation_date, o.posting_sequence,
        SUM(CASE WHEN l.direction = 'increase' THEN l.amount::numeric ELSE -l.amount::numeric END) AS delta
    FROM balance_operations o
    -- OFFSET 0 keeps movement lookup parameterized by each date-bounded document.
    JOIN LATERAL (
        SELECT account_id, direction, amount FROM balance_operation_lines
        WHERE operation_id = o.id AND company_id = o.company_id OFFSET 0
    ) l ON TRUE
    JOIN memberships m ON m.account_id = l.account_id
    JOIN targets t ON t.target = m.target
    WHERE o.company_id = :company AND o.status = 'posted' AND o.operation_date > :date
    GROUP BY m.target, o.id
), checkpoints AS (
    SELECT balance FROM current_totals
    UNION ALL
    SELECT c.balance - SUM(f.delta) OVER (
        PARTITION BY f.target ORDER BY f.operation_date DESC, f.posting_sequence DESC
        ROWS UNBOUNDED PRECEDING
    ) AS balance
    FROM future_changes f JOIN current_totals c ON c.target = f.target
)
SELECT 1 FROM checkpoints WHERE balance > CAST(:maximum AS numeric) OR balance < CAST(:minimum AS numeric) LIMIT 1
SQL, ['company' => $companyId, 'operation' => $operationId, 'date' => $date, 'maximum' => (string) \PHP_INT_MAX, 'minimum' => (string) \PHP_INT_MIN]);
        if (false !== $overflow) {
            throw new BalanceLedgerException('Остаток статьи или стороны баланса выходит за допустимый диапазон на своей или последующей дате.');
        }
    }

    private function updateAccountState(string $companyId, string $accountId, string $delta, string $date, int $version, string $sequence, bool $deferNegative): void
    {
        $account = $this->account($companyId, $accountId);
        $current = $this->connection->fetchOne('SELECT balance FROM balance_account_states WHERE company_id = :company AND account_id = :account', ['company' => $companyId, 'account' => $accountId]);
        if (false === $current && $this->connection->fetchOne("SELECT 1 FROM balance_operation_lines l JOIN balance_operations o ON o.id = l.operation_id AND o.company_id = l.company_id WHERE l.company_id = :company AND l.account_id = :account AND o.status = 'posted' AND o.posting_sequence < :sequence LIMIT 1", ['company' => $companyId, 'account' => $accountId, 'sequence' => $sequence])) {
            throw new BalanceLedgerException('Отсутствует сохраненный остаток использованного счета. Владелец должен восстановить остатки из журнала.', 409);
        }
        $balance = bcadd(false === $current ? '0' : (string) $current, $delta, 0);
        if ($deferNegative) {
            $account['allow_negative'] = true;
        }
        $this->assertAccountBalance($balance, $account);
        // New documents have the latest posting sequence, so existing documents
        // on the same date precede this insertion. Walk only strictly later dates
        // backwards from the updated current state to the insertion boundary.
        $rows = $this->connection->fetchAllAssociative("SELECT l.direction, l.amount, o.request_key ~ '^(cash|accrual):.*:post$' AND LAG(o.request_key) OVER w = left(o.request_key, -5) || ':reverse' AND LAG(o.request_hash) OVER w = o.request_hash AND LAG(o.posting_sequence) OVER w = o.posting_sequence - 1 AS paired FROM balance_operations o JOIN LATERAL (SELECT direction, amount FROM balance_operation_lines WHERE operation_id = o.id AND company_id = o.company_id AND account_id = :account OFFSET 0) l ON TRUE WHERE o.company_id = :company AND o.status = 'posted' AND o.operation_date > :date WINDOW w AS (PARTITION BY o.operation_date ORDER BY o.posting_sequence) ORDER BY o.operation_date DESC, o.posting_sequence DESC", ['company' => $companyId, 'account' => $accountId, 'date' => $date]);
        $historical = $balance;
        foreach ($rows as $row) {
            $historical = 'increase' === $row['direction'] ? bcsub($historical, (string) $row['amount'], 0) : bcadd($historical, (string) $row['amount'], 0);
            // Внутри однодневной пары ДДС нет отдельной точки проверки остатка.
            if ($row['paired']) {
                LedgerAmount::assertRange($historical);
                continue;
            }
            $this->assertAccountBalance($historical, $account);
        }
        $this->storeAccountState($companyId, $accountId, $balance, $version);
    }

    private function storeAccountState(string $companyId, string $accountId, string $balance, int $version): void
    {
        LedgerAmount::assertRange($balance);
        $this->connection->executeStatement('INSERT INTO balance_account_states (id, company_id, account_id, balance, journal_version, updated_at) VALUES (:id, :company, :account, :balance, :version, :now) ON CONFLICT (company_id, account_id) DO UPDATE SET balance = EXCLUDED.balance, journal_version = EXCLUDED.journal_version, updated_at = EXCLUDED.updated_at', ['id' => Uuid::uuid7()->toString(), 'company' => $companyId, 'account' => $accountId, 'balance' => $balance, 'version' => $version, 'now' => $this->now()]);
    }

    /** @param array<string, mixed> $account */
    private function assertAccountBalance(string $balance, array $account): void
    {
        LedgerAmount::assertRange($balance);
        if (!$account['allow_negative'] && bccomp($balance, '0', 0) < 0) {
            throw new BalanceLedgerException(self::NEGATIVE_BALANCE.' «'.$account['name'].'» на своей или последующей дате.');
        }
    }

    /** @return array<string, mixed> */
    private function account(string $companyId, string $id): array
    {
        if (!Uuid::isValid($id)) {
            throw new BalanceLedgerException('Счет не найден.', 404);
        }
        $account = $this->connection->fetchAssociative('SELECT a.id, a.name, a.allow_negative, a.is_archived, c.type, c.is_archived AS article_archived FROM balance_accounts a JOIN balance_articles c ON c.id = a.article_id AND c.company_id = a.company_id WHERE a.company_id = :company AND a.id = :id', ['company' => $companyId, 'id' => $id]);
        if (false === $account) {
            throw new BalanceLedgerException('Счет не найден в активной компании.', 404);
        }

        $account['article_archived'] = (bool) $this->connection->fetchOne('WITH RECURSIVE ancestors AS (SELECT c.id, c.parent_id, c.is_archived FROM balance_articles c JOIN balance_accounts a ON a.article_id = c.id AND a.company_id = c.company_id WHERE a.company_id = :company AND a.id = :id UNION ALL SELECT p.id, p.parent_id, p.is_archived FROM balance_articles p JOIN ancestors c ON c.parent_id = p.id WHERE p.company_id = :company) SELECT COALESCE(BOOL_OR(is_archived), FALSE) FROM ancestors', ['company' => $companyId, 'id' => $id]);

        return $account;
    }

    /** @return array<string, mixed> */
    private function operation(string $companyId, string $id): array
    {
        if (!Uuid::isValid($id)) {
            throw new BalanceLedgerException('Документ не найден.', 404);
        }
        $operation = $this->connection->fetchAssociative('SELECT id, number, kind, operation_date, status, reason, version, original_operation_id, request_key, request_hash FROM balance_operations WHERE company_id = :company AND id = :id', ['company' => $companyId, 'id' => $id]);
        if (false === $operation) {
            throw new BalanceLedgerException('Документ не найден в активной компании.', 404);
        }

        return $operation;
    }

    /** @return list<array<string, mixed>> */
    private function lines(string $companyId, string $id): array
    {
        return $this->connection->fetchAllAssociative('SELECT account_id, direction, amount FROM balance_operation_lines WHERE company_id = :company AND operation_id = :id ORDER BY account_id', ['company' => $companyId, 'id' => $id]);
    }

    /** @param array<string, mixed> $document */
    private function assertDraftVersion(array $document, ?int $version): void
    {
        if ('draft' !== $document['status'] || (int) $document['version'] !== $version) {
            throw new BalanceLedgerException('Документ уже проведен или изменен. Обновите страницу.', 409);
        }
    }

    /** @param array<string, mixed> $changes */
    private function audit(string $companyId, string $actorId, string $type, string $id, string $action, array $changes): void
    {
        $this->connection->insert('balance_audit_events', ['id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'object_type' => $type, 'object_id' => $id, 'action' => $action, 'author_id' => $actorId, 'changes' => json_encode($changes, \JSON_THROW_ON_ERROR), 'created_at' => $this->now()]);
    }

    private function signedMinor(string $value, string $currency): string
    {
        $negative = str_starts_with($value, '-');
        $minor = LedgerAmount::minor($negative ? substr($value, 1) : $value, $currency, true);

        return $negative && '0' !== $minor ? '-'.$minor : $minor;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s.u');
    }
}
