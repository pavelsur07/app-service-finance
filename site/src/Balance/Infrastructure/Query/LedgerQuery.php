<?php

declare(strict_types=1);

namespace App\Balance\Infrastructure\Query;

use App\Balance\Application\CashPostingSettings;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

final class LedgerQuery
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function cashEnabled(string $companyId): bool
    {
        return (bool) $this->db->fetchOne("SELECT cash_settings->>'owner' IS NOT NULL FROM balance_books WHERE company_id=?", [$companyId]);
    }

    /** @param list<string> $ids
     * @return array<string,array<string,mixed>>
     */
    public function cashStates(string $companyId, array $ids, bool $withTiming = false): array
    {
        // Не включать изменчивые данные аренды в контрольную сумму предпросмотра ДДС.
        $timing = $withTiming ? "s.due>clock_timestamp() + interval '2 seconds' AS leased,s.due<CURRENT_TIMESTAMP - interval '5 minutes' AS late," : '';

        return $this->db->fetchAllAssociativeIndexed('SELECT s.source_id,s.document_id,s.failure,s.due,'.$timing.'s.fingerprint,o.operation_date FROM balance_cash_sources s LEFT JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id WHERE s.company_id=? AND s.source_id IN (?)', [$companyId, $ids], [ParameterType::STRING, ArrayParameterType::STRING]);
    }

    /** @return array{document_id: string|null, number: int|string|null, failure: string|null, due: string|null}|null отметка документа ОПиУ; null — он не начислялся */
    public function accrualState(string $companyId, string $sourceId): ?array
    {
        /** @var array{document_id: string|null, number: int|string|null, failure: string|null, due: string|null}|false $row */
        $row = $this->db->fetchAssociative('SELECT s.document_id,o.number,s.failure,s.due FROM balance_accrual_sources s LEFT JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id WHERE s.company_id=? AND s.source_id=?', [$companyId, $sourceId]);

        return false === $row ? null : $row;
    }

    /**
     * Счета расчётов действующих проводок ДДС: изменение прибыли в рублях, которое закроет оплату.
     *
     * @param list<string> $ids
     *
     * @return array<string, array<string, string>> id операции ДДС => счёт => сумма со знаком
     */
    public function paymentAccounts(string $companyId, array $ids): array
    {
        $result = [];
        foreach ($this->db->fetchAllAssociative(<<<'SQL'
            SELECT s.source_id,l.account_id,(SUM(CASE WHEN (c.type='asset')=(l.direction='increase') THEN -l.amount::numeric ELSE l.amount::numeric END)/100)::numeric(20,2)::text AS amount FROM balance_cash_sources s
            JOIN balance_operation_lines l ON l.company_id=s.company_id AND l.operation_id=s.document_id
            JOIN balance_accounts a ON a.company_id=l.company_id AND a.id=l.account_id
            JOIN balance_articles c ON c.company_id=a.company_id AND c.id=a.article_id
            WHERE s.company_id=? AND s.source_id IN (?) AND c.code NOT IN (?) GROUP BY s.source_id,l.account_id ORDER BY s.source_id,l.account_id
            SQL, [$companyId, $ids, CashPostingSettings::MONEY_ARTICLES], [ParameterType::STRING, ArrayParameterType::STRING, ArrayParameterType::STRING]) as $row) {
            $result[(string) $row['source_id']][(string) $row['account_id']] = (string) $row['amount'];
        }

        return $result;
    }

    /** @return list<string> операции ДДС, которые не провелись и не ждут повтора */
    public function cashFailures(string $companyId): array
    {
        return $this->db->fetchFirstColumn('SELECT source_id FROM balance_cash_sources WHERE company_id=? AND failure IS NOT NULL AND due IS NULL', [$companyId]);
    }

    /** Последний день закрытых периодов; пусто — закрытых нет. */
    public function closedThrough(string $companyId): string
    {
        $month = $this->db->fetchOne('SELECT MAX(month) FROM balance_periods WHERE company_id=? AND is_closed', [$companyId]);

        return $month ? LedgerAmount::date($month)->format('Y-m-t') : '';
    }

    /** @return array<string, mixed>|null */
    public function book(string $companyId): ?array
    {
        return $this->db->fetchAssociative('SELECT id,company_id,currency,start_date,initialized,version,next_document_number,next_posting_sequence FROM balance_books WHERE company_id = ?', [$companyId]) ?: null;
    }

    /**
     * @param bool $withUsage добавить `has_postings` и `deletable` — те же условия, что `BalanceStructureService`
     *                        проверяет при правке и удалении счёта
     *
     * @return list<array<string, mixed>>
     */
    public function accounts(string $companyId, bool $withUsage = false): array
    {
        $usage = $withUsage ? <<<'SQL'
,EXISTS(SELECT 1 FROM balance_operation_lines l JOIN balance_operations o ON o.company_id=l.company_id AND o.id=l.operation_id WHERE l.company_id=a.company_id AND l.account_id=a.id AND o.status='posted') AS has_postings,
 NOT EXISTS(SELECT 1 FROM balance_operation_lines l WHERE l.company_id=a.company_id AND l.account_id=a.id)
 AND NOT EXISTS(SELECT 1 FROM balance_audit_events e WHERE e.company_id=a.company_id AND e.object_type='account' AND e.object_id=a.id AND e.action='document_referenced') AS deletable
SQL : '';

        return $this->db->fetchAllAssociative('SELECT a.id,a.company_id,a.article_id,a.code,a.name,a.allow_negative,a.is_archived, c.type, c.name AS article_name, COALESCE(s.balance, 0)::text AS balance,s.updated_at AS balance_updated_at,s.journal_version'.$usage.' FROM balance_accounts a JOIN balance_articles c ON c.company_id=a.company_id AND c.id=a.article_id LEFT JOIN balance_account_states s ON s.company_id=a.company_id AND s.account_id=a.id WHERE a.company_id=? ORDER BY c.sort_order,c.name,a.name,a.id', [$companyId]);
    }

    /** Название другого счёта компании с этим кодом. */
    public function accountNameByCode(string $companyId, string $code, ?string $exceptId): ?string
    {
        $name = $this->db->fetchOne('SELECT name FROM balance_accounts WHERE company_id=? AND code=? AND id<>? LIMIT 1', [$companyId, $code, $exceptId ?? Uuid::NIL]);

        return false === $name ? null : (string) $name;
    }

    /** @return list<array<string,mixed>> */
    public function articles(string $companyId): array
    {
        return $this->db->fetchAllAssociative('SELECT id,name,code,type,kind,parent_id,level,sort_order,is_visible,is_archived FROM balance_articles WHERE company_id=? ORDER BY level,sort_order,name,id', [$companyId]);
    }

    /** @return list<array<string,mixed>> */
    public function categories(string $companyId): array
    {
        $children = [];
        foreach ($this->articles($companyId) as $article) {
            $children[(string) ($article['parent_id'] ?? '')][] = $article;
        }
        $walk = function (string $parent, array $path) use (&$walk, $children): array {
            $rows = [];
            foreach ($children[$parent] ?? [] as $article) {
                $article['articlePath'] = [...$path, ['id' => $article['id'], 'name' => $article['name']]];
                $article['path_name'] = implode(' / ', array_column($article['articlePath'], 'name'));
                $rows[] = $article;
                array_push($rows, ...$walk((string) $article['id'], $article['articlePath']));
            }

            return $rows;
        };

        return $walk('', []);
    }

    /** @return array<string,mixed> */
    public function category(string $companyId, string $id): array
    {
        $this->assertId($id);

        return $this->db->fetchAssociative('SELECT id,name,code,type,kind,parent_id,level,sort_order,is_visible,is_archived FROM balance_articles WHERE company_id=? AND id=?', [$companyId, $id]) ?: throw new BalanceLedgerException('Статья не найдена.', 404);
    }

    /** @return array<string,mixed> */
    public function account(string $companyId, string $id): array
    {
        $this->assertId($id);

        return $this->db->fetchAssociative('SELECT a.id,a.article_id,a.code,a.name,a.allow_negative,a.is_archived,c.type,c.name AS article_name,COALESCE(s.balance,0)::text AS balance,s.updated_at AS balance_updated_at,s.journal_version FROM balance_accounts a JOIN balance_articles c ON c.company_id=a.company_id AND c.id=a.article_id LEFT JOIN balance_account_states s ON s.company_id=a.company_id AND s.account_id=a.id WHERE a.company_id=? AND a.id=?', [$companyId, $id]) ?: throw new BalanceLedgerException('Счет не найден.', 404);
    }

    /** @return array<string, mixed> */
    public function statement(string $companyId, string $from, string $to): array
    {
        self::date($from);
        self::date($to);
        if ($from > $to) {
            throw new BalanceLedgerException('Начало периода позже окончания.');
        }

        return $this->snapshot(function () use ($companyId, $from, $to): array {
            $book = $this->book($companyId);
            $started = null !== $book && (bool) $book['initialized'] && $book['start_date'] <= $to;
            $effectiveFrom = $started ? max($from, (string) $book['start_date']) : null;
            $rows = $this->db->fetchAllAssociative(<<<'SQL'
SELECT a.id,a.name,a.code,a.article_id,a.is_archived,c.type,c.name AS article_name,
 COALESCE(SUM(CASE WHEN o.operation_date < :from OR o.kind='opening' THEN CASE WHEN l.direction='increase' THEN l.amount::numeric ELSE -l.amount::numeric END ELSE 0 END),0)::text AS opening,
 COALESCE(SUM(CASE WHEN o.operation_date >= :from AND o.kind<>'opening' AND l.direction='increase' THEN l.amount::numeric ELSE 0 END),0)::text AS increase,
 COALESCE(SUM(CASE WHEN o.operation_date >= :from AND o.kind<>'opening' AND l.direction='decrease' THEN l.amount::numeric ELSE 0 END),0)::text AS decrease
FROM balance_accounts a JOIN balance_articles c ON c.company_id=a.company_id AND c.id=a.article_id
LEFT JOIN (balance_operation_lines l JOIN balance_operations o ON o.company_id=l.company_id AND o.id=l.operation_id AND o.status='posted' AND o.operation_date<=:to) ON l.company_id=a.company_id AND l.account_id=a.id
WHERE a.company_id=:company GROUP BY a.id,c.type,c.name ORDER BY c.name,a.name,a.id
SQL, ['company' => $companyId, 'from' => $effectiveFrom ?? $from, 'to' => $to]);
            $asset = '0';
            $passive = '0';
            foreach ($rows as &$row) {
                $row['closing'] = bcsub(bcadd((string) $row['opening'], (string) $row['increase'], 0), (string) $row['decrease'], 0);
                if ('asset' === $row['type']) {
                    $asset = bcadd($asset, $row['closing'], 0);
                } else {
                    $passive = bcadd($passive, $row['closing'], 0);
                }
            }
            unset($row);
            LedgerAmount::assertRange($asset);
            LedgerAmount::assertRange($passive);
            foreach ($rows as $row) {
                foreach (['opening', 'closing'] as $key) {
                    LedgerAmount::assertRange((string) $row[$key]);
                }
            }

            return ['from' => $from, 'to' => $to, 'effective_from' => $effectiveFrom, 'accounting_started' => $started, 'accounts' => $rows, 'asset' => $asset, 'passive' => $passive, 'difference' => bcsub($asset, $passive, 0)];
        });
    }

    /** @return array<string, mixed> */
    public function balance(string $companyId, string $date): array
    {
        return $this->snapshot(function () use ($companyId, $date): array {
            $book = $this->book($companyId);

            return $this->statement($companyId, $date, $date) + ['book' => $book, 'articles' => $this->articles($companyId), 'initialized' => null !== $book && (bool) $book['initialized'] && $book['start_date'] <= $date];
        });
    }

    /** Черновики с датой не позже указанной: в остатки они не входят. */
    public function draftsThrough(string $companyId, string $date): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) FROM balance_operations WHERE company_id=? AND status='draft' AND operation_date<=?", [$companyId, $date]);
    }

    /** @return array<string,mixed> */
    public function document(string $companyId, string $id): array
    {
        $this->assertId($id);

        return $this->snapshot(function () use ($companyId, $id): array {
            $document = $this->db->fetchAssociative('SELECT id,number,kind,operation_date,status,reason,author_id,posted_by,posted_at,posting_sequence,original_operation_id,request_key,version,created_at,updated_at FROM balance_operations WHERE company_id=? AND id=?', [$companyId, $id]);
            if (false === $document) {
                throw new BalanceLedgerException('Документ не найден.', 404);
            }
            $document['lines'] = $this->db->fetchAllAssociative('SELECT l.id,l.account_id,l.direction,l.amount::text AS amount,a.name AS account_name,a.article_id,c.type FROM balance_operation_lines l JOIN balance_accounts a ON a.company_id=l.company_id AND a.id=l.account_id JOIN balance_articles c ON c.company_id=a.company_id AND c.id=a.article_id WHERE l.company_id=? AND l.operation_id=? ORDER BY l.id', [$companyId, $id]);
            $document['reversal_id'] = $this->db->fetchOne('SELECT id FROM balance_operations WHERE company_id=? AND original_operation_id=?', [$companyId, $id]) ?: null;
            $target = $this->db->fetchOne("SELECT changes FROM balance_audit_events WHERE company_id=? AND object_type='operation' AND object_id=? AND action='target_prepared' ORDER BY created_at DESC,id DESC LIMIT 1", [$companyId, $id]);
            $document['target_preparation'] = false === $target ? null : json_decode((string) $target, true, 512, \JSON_THROW_ON_ERROR);

            return $document;
        });
    }

    /** @return list<array<string,mixed>> */
    public function periods(string $companyId): array
    {
        return $this->db->fetchAllAssociative('SELECT id,month,is_closed,changed_by,reason,changed_at FROM balance_periods WHERE company_id=? ORDER BY month DESC', [$companyId]);
    }

    /** @return list<array<string,mixed>> */
    public function grants(string $companyId): array
    {
        return $this->db->fetchAllAssociative('SELECT id,user_id,can_prepare,can_post,can_manage_periods,can_reopen_periods FROM balance_access_grants WHERE company_id=? ORDER BY user_id', [$companyId]);
    }

    /** @return array<string,mixed> */
    public function audit(string $companyId, string $type, string $id, int $page = 1): array
    {
        $this->assertId($id);
        $page = max(1, $page);

        return $this->snapshot(function () use ($companyId, $type, $id, $page): array {
            $params = [$companyId, $type, $id];
            $total = (int) $this->db->fetchOne('SELECT COUNT(*) FROM balance_audit_events WHERE company_id=? AND object_type=? AND object_id=?', $params);
            $this->assertPage($page, $total);
            $items = $this->db->fetchAllAssociative('SELECT id,object_type,object_id,action,author_id,changes,created_at FROM balance_audit_events WHERE company_id=? AND object_type=? AND object_id=? ORDER BY created_at DESC,id DESC LIMIT 50 OFFSET '.(($page - 1) * 50), $params);

            return $this->page($items, $total, $page);
        });
    }

    private function assertPage(int $page, int $total): void
    {
        $pages = max(1, (int) ceil($total / 50));
        if ($page > $pages) {
            throw new BalanceLedgerException('Запрошенная страница не существует.', 422);
        }
    }

    /**
     * @param list<array<string,mixed>> $items
     *
     * @return array<string,mixed>
     */
    private function page(array $items, int $total, int $page): array
    {
        $pager = new \Pagerfanta\Pagerfanta(new \Pagerfanta\Adapter\FixedAdapter($total, $items));
        $pager->setMaxPerPage(50);
        try {
            $pager->setCurrentPage($page);
        } catch (\Pagerfanta\Exception\OutOfRangeCurrentPageException) {
            throw new BalanceLedgerException('Запрошенная страница не существует.', 422);
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => 50, 'pager' => $pager];
    }

    private function assertId(string $id): void
    {
        if (!Uuid::isValid($id)) {
            throw new BalanceLedgerException('Объект учета не найден.', 404);
        }
    }

    public static function date(string $date): \DateTimeImmutable
    {
        $value = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('Europe/Moscow'));
        if (false === $value || $value->format('Y-m-d') !== $date) {
            throw new BalanceLedgerException('Некорректная дата.');
        }

        return $value;
    }

    /**
     * Несколько чтений одним снимком БД: параллельное проведение не даст им разные версии учёта.
     *
     * @template T
     *
     * @param callable():T $read
     *
     * @return T
     */
    public function snapshot(callable $read): mixed
    {
        $native = $this->db->getNativeConnection();
        if ($this->db->isTransactionActive() || ($native instanceof \PDO && $native->inTransaction())) {
            return $read();
        }

        return $this->db->transactional(function () use ($read): mixed {
            $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $read();
        });
    }
}
