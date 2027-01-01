<?php

declare(strict_types=1);

namespace App\Balance\Infrastructure\Query;

use App\Balance\Application\HistoryPresenter;
use App\Company\Facade\CompanyFacade;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class BalanceHistoryQuery
{
    private const OBJECTS = [
        'account' => ['balance_accounts', 'name', '/balance/accounts/%s/card', 'Удалённый счёт'],
        'article' => ['balance_articles', 'name', '/balance/articles/%s/card', 'Удалённая статья'],
        'operation' => ['balance_operations', "concat('Документ № ',number)", '/balance/documents/%s', 'Удалённый документ'],
        'period' => ['balance_periods', "to_char(month,'MM.YYYY')", '/balance/periods', 'Период'],
        'book' => ['balance_books', "'Книга учёта'", '/balance/setup', 'Книга учёта'],
        'access' => ['balance_access_grants', "'Права доступа'", '/balance/access', 'Права доступа'],
    ];

    public function __construct(private Connection $db, private CompanyFacade $companies, private LedgerQuery $ledger, private HistoryPresenter $presenter)
    {
    }

    /** @return array{title:string,href:?string} */
    public function subject(string $companyId, string $type, string $id): array
    {
        if (!isset(self::OBJECTS[$type]) || !Uuid::isValid($id)) {
            throw new NotFoundHttpException();
        }
        [$table,$column,$url,$fallback] = self::OBJECTS[$type];
        $key = 'access' === $type ? 'user_id' : 'id';
        $name = $this->db->fetchOne("SELECT $column FROM $table WHERE company_id=? AND $key=?", [$companyId, $id]);
        if ('access' === $type) {
            $members = array_column($this->companies->listMembers($companyId), 'label', 'id');
            $name = $members[strtolower($id)] ?? $name;
        }
        if (false !== $name) {
            return ['title' => (string) $name, 'href' => sprintf($url, $id)];
        }
        $last = $this->db->fetchOne("SELECT COALESCE(changes->'after'->>'name',changes->>'name','Документ № '||(changes->>'number')) AS title FROM balance_audit_events WHERE company_id=? AND object_type=? AND object_id=? ORDER BY (COALESCE(changes->'after'->>'name',changes->>'name',changes->>'number') IS NULL),created_at DESC,id DESC LIMIT 1", [$companyId, $type, $id]);
        if (false === $last) {
            throw new NotFoundHttpException();
        }

        return ['title' => $last ?? $fallback, 'href' => null];
    }

    /** @return array<string,mixed> */
    public function page(string $companyId, string $type, string $id, int $page): array
    {
        $subject = $this->subject($companyId, $type, $id);
        $data = $this->ledger->audit($companyId, $type, $id, $page);
        $rows = array_reverse($data['items']);
        $previous = [];
        $actions = match ($type) {
            'operation' => ['create_draft', 'update_draft'],'access' => ['grant_changed'],'book' => ['configure'],default => [],
        };
        if ($actions && $rows && $data['total'] > $data['page'] * 50) {
            $raw = $this->db->fetchOne('SELECT changes FROM balance_audit_events WHERE company_id=? AND object_type=? AND object_id=? AND (created_at,id)<(?,?) AND action IN (?) ORDER BY created_at DESC,id DESC LIMIT 1', [$companyId, $type, $id, $rows[0]['created_at'], $rows[0]['id'], $actions], [5 => ArrayParameterType::STRING]);
            if (false !== $raw) {
                $previous = json_decode($raw, true, flags: \JSON_THROW_ON_ERROR);
            }
        }
        foreach ($rows as $i => $event) {
            $rows[$i]['changes'] = json_decode($event['changes'], true, flags: \JSON_THROW_ON_ERROR);
        }
        $names = $this->references($companyId, [$previous, ...array_column($rows, 'changes')]);
        $authors = $this->companies->userEmails(array_values(array_filter(array_column($rows, 'author_id'))));
        $members = array_column($this->companies->listMembers($companyId), 'label', 'id');
        $currency = $this->ledger->book($companyId)['currency'] ?? 'RUB';
        // После удаления последнего черновика валюту книги можно сменить.
        if ('operation' === $type && null === $subject['href'] && $rows) {
            $original = $this->db->fetchOne(<<<'SQL'
                SELECT changes->>'currency' FROM balance_audit_events
                WHERE company_id=? AND object_type='book' AND action='configure'
                  AND (created_at,id)<=(?,?)
                ORDER BY created_at DESC,id DESC LIMIT 1
                SQL, [$companyId, $rows[0]['created_at'], $rows[0]['id']]);
            $currency = $original ?: $currency;
        }
        $items = [];
        foreach ($rows as $event) {
            $author = $event['author_id'];
            $items[] = ['id' => $event['id'], 'time' => (new \DateTimeImmutable($event['created_at'], new \DateTimeZone('Europe/Moscow')))->format('d.m.Y H:i'), 'author' => null === $author ? 'Сервис' : (($authors[$author] ?? 'Участник').(isset($members[$author]) ? '' : ' (бывший участник)'))] + $this->presenter->event($event['action'], $event['changes'], $previous, $names, $currency);
            if (in_array($event['action'], $actions, true)) {
                $previous = $event['changes'];
            }
        }

        return ['object' => $subject, 'items' => array_reverse($items), 'first' => ($data['page'] - 1) * 50 + 1, 'total' => $data['total']];
    }

    /** @param list<array<string,mixed>> $events
     * @return array<string,array<string,string>>
     */
    private function references(string $companyId, array $events): array
    {
        $ids = [];
        array_walk_recursive($events, static function (mixed $value, string|int $key) use (&$ids): void {
            $type = match ($key) {
                'article_id','parentId','parent_id' => 'article','documentId' => 'operation','accountId' => 'account',default => null,
            };
            if ($type && is_string($value) && Uuid::isValid($value)) {
                $ids[$type][$value] = $value;
            }
        });
        $names = [];
        foreach ($ids as $type => $values) {
            [$table,$column] = self::OBJECTS[$type];
            $names[$type] = $this->db->fetchAllKeyValue("SELECT id,$column FROM $table WHERE company_id=? AND id IN (?)", [$companyId, array_values($values)], [1 => ArrayParameterType::STRING]);
        }

        return $names;
    }
}
