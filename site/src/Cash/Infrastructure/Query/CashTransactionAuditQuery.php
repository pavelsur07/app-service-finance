<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Api\Request\CashAuditRequest;
use App\Cash\Api\Request\CashPageRequest;
use App\Cash\Api\Response\CashTransactionAuditListResponse;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Company\Facade\CompanyFacade;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class CashTransactionAuditQuery
{
    private const SCOPE = 'a.company_id = :company AND a.entity_class = :class';

    public function __construct(private Connection $db, private CompanyFacade $companies)
    {
    }

    public function page(string $companyId, CashAuditRequest $filter): CashTransactionAuditListResponse
    {
        $params = ['company' => $companyId, 'class' => CashTransaction::class];
        $actors = $this->db->fetchFirstColumn('SELECT DISTINCT a.actor_user_id FROM audit_log a WHERE '.self::SCOPE.' AND a.actor_user_id IS NOT NULL', $params);
        $emails = $this->companies->userEmails($actors);
        $where = [self::SCOPE];
        if ('system' === $filter->actor) {
            $where[] = 'a.actor_user_id IS NULL';
        } elseif (null !== $filter->actor) {
            if (!in_array(strtolower($filter->actor), $actors, true)) {
                throw new NotFoundHttpException('Автор не найден.');
            }
            $where[] = 'a.actor_user_id = :actor';
            $params['actor'] = $filter->actor;
        }
        foreach (['from' => 'a.created_at >= :from', 'to' => "a.created_at < CAST(:to AS date) + INTERVAL '1 day'", 'action' => 'a.action = :action', 'transaction' => 'a.entity_id = :transaction'] as $name => $condition) {
            if (null !== $filter->{$name}) {
                $where[] = $condition;
                $params[$name] = $filter->{$name};
            }
        }
        $term = trim($filter->q ?? '');
        if ('' !== $term) {
            $compact = preg_replace('/\s+/u', '', $term) ?? '';
            $amount = strtr(preg_replace('/\p{Sc}$/u', '', $compact) ?? '', [',' => '.', '−' => '-']);
            $params['term'] = $term;
            $search = 'strpos(lower(t.description), lower(:term)) > 0 OR strpos(lower(cp.display_name), lower(:term)) > 0 OR strpos(lower(cp.name), lower(:term)) > 0';
            if (preg_match('/^[+-]?\d+(?:\.\d{1,2})?$/D', $amount)) {
                $search .= ' OR t.amount = :amount';
                $params['amount'] = ltrim($amount, '+-');
            }
            $where[] = 'a.entity_id IN (
                SELECT t.id::text FROM cash_transaction t
                LEFT JOIN counterparty cp ON cp.company_id = t.company_id AND cp.id = t.counterparty_id
                WHERE t.company_id = :company AND ('.$search.')
            )';
        }

        // В журнале entity_id текстовый. Для страницы присоединяем операции уже после LIMIT.
        $join = <<<'SQL'
             LEFT JOIN cash_transaction t ON t.company_id = a.company_id
              AND t.id = CASE WHEN a.entity_id ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$' THEN a.entity_id::uuid END
             LEFT JOIN counterparty cp ON cp.company_id = a.company_id AND cp.id = t.counterparty_id
            SQL;
        $source = ' FROM audit_log a WHERE '.implode(' AND ', $where);
        $total = (int) $this->db->fetchOne('SELECT count(*)'.$source, $params);
        $limit = CashPageRequest::LIMIT;
        $order = ' ORDER BY a.created_at DESC, a.id DESC';
        $page = ' LIMIT '.$limit.' OFFSET '.(($filter->page - 1) * $limit);
        $select = <<<'SQL'
            SELECT a.id, a.created_at, a.action, a.actor_user_id, a.entity_id, a.diff,
                   t.occurred_at::date AS day, COALESCE(NULLIF(cp.display_name, ''), cp.name, t.description) AS label,
                   CASE WHEN t.direction = 'OUTFLOW' THEN -t.amount ELSE t.amount END AS amount, t.currency
            SQL;
        $sql = $select.' FROM (SELECT a.*'.$source.$order.$page.') a '.$join.$order;
        $items = [];
        foreach ($this->db->fetchAllAssociative($sql, $params) as $row) {
            $actor = $row['actor_user_id'];
            $items[] = [
                'id' => $row['id'],
                'created_at' => (new \DateTimeImmutable($row['created_at']))->format(\DATE_ATOM),
                'action' => $row['action'],
                'actor' => null === $actor ? null : ($emails[$actor] ?? $actor),
                'transaction_id' => $row['entity_id'],
                'operation' => null === $row['day'] ? null : [
                    'date' => $row['day'], 'label' => $row['label'], 'amount' => $row['amount'], 'currency' => $row['currency'],
                ],
                'diff' => null === $row['diff'] ? null : (json_decode($row['diff'], true, flags: \JSON_THROW_ON_ERROR) ?: null),
            ];
        }
        usort($actors, static fn (string $a, string $b): int => ($emails[$a] ?? $a) <=> ($emails[$b] ?? $b));

        return new CashTransactionAuditListResponse($items, $total, $filter->page, $limit,
            array_map(static fn (string $id): array => ['id' => $id, 'email' => $emails[$id] ?? $id], $actors));
    }

    /**
     * Оба плеча перевода удаляются вместе. Берём событие операции списания.
     *
     * @param list<string> $ids
     *
     * @return array<string, string>
     */
    public function deletionAuthors(string $companyId, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $rows = $this->db->fetchAllKeyValue(
            "SELECT DISTINCT ON (a.entity_id) a.entity_id, CASE WHEN a.action = 'SOFT_DELETE' THEN a.actor_user_id END FROM audit_log a WHERE ".self::SCOPE."
             AND a.entity_id IN (:ids) AND a.action IN ('SOFT_DELETE', 'RESTORE')
             ORDER BY a.entity_id, a.created_at DESC, a.id DESC",
            ['company' => $companyId, 'class' => CashTransaction::class, 'ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );
        $emails = $this->companies->userEmails(array_values(array_filter($rows)));

        return array_filter(array_map(static fn ($id) => $emails[$id] ?? null, $rows));
    }
}
