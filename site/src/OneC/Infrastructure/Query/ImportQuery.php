<?php

declare(strict_types=1);

namespace App\OneC\Infrastructure\Query;

use App\Company\Enum\CompanyModule;
use App\Company\Facade\CompanyModules;
use App\OneC\Exception\OneCApiException;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final readonly class ImportQuery
{
    private const PAGE_SIZE = 25;

    public function __construct(
        private CompanyModules $modules,
        private Connection $db,
        private RateLimiterFactory $onecImportsLimiter,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string,mixed> */
    public function read(#[\SensitiveParameter] string $token, ?string $id, bool $errorsOnly, int $page): array
    {
        $hash = hash('sha256', $token);
        $connection = $this->db->fetchAssociative("SELECT id, company_id FROM onec_connection WHERE token_hash = ? AND status = 'connected'", [$hash]);
        if (false === $connection) {
            throw new OneCApiException(401, 'invalid_token', 'Нужен токен действующего подключения после рукопожатия.');
        }
        if (\in_array(CompanyModule::ONEC->value, $this->modules->disabled($connection['company_id']), true)) {
            throw new OneCApiException(403, 'disabled', 'Модуль 1С отключён.');
        }
        if (!$this->onecImportsLimiter->create($connection['id'])->consume()->isAccepted()) {
            throw new OneCApiException(429, 'rate_limited', 'Повторите запрос через минуту.');
        }
        $params = [$connection['id'], $connection['company_id'], $hash];
        $filter = '';
        if (null !== $id) {
            $filter = ' AND p.package_id = ?';
            $params[] = $id;
        }
        $offset = null === $id ? ($page - 1) * self::PAGE_SIZE : 0;
        $rows = $this->db->fetchAllAssociative(<<<SQL
            WITH recent AS (
                SELECT p.connection_id, p.package_id, p.kind, p.period_from, p.period_to, p.parts_total,
                    COUNT(*) AS parts_received, MAX(p.received_at) AS received_at
                FROM onec_package p JOIN onec_connection c ON c.id = p.connection_id
                WHERE c.id = ? AND c.company_id = ? AND c.token_hash = ? AND c.status = 'connected' $filter
                GROUP BY p.connection_id, p.package_id, p.kind, p.period_from, p.period_to, p.parts_total
                ORDER BY MAX(p.received_at) DESC, p.package_id DESC LIMIT 26 OFFSET $offset
            )
            SELECT r.package_id, r.kind, r.period_from, r.period_to, r.parts_total, r.parts_received, r.received_at,
                first_part.queued_at, first_part.import_result - 'reconciliation' AS result
            FROM recent r LEFT JOIN onec_package first_part ON first_part.connection_id = r.connection_id
                AND first_part.package_id = r.package_id AND first_part.part = 1
            ORDER BY r.received_at DESC, r.package_id DESC
            SQL, $params);
        $items = [];
        $timezone = $this->clock->now()->getTimezone();
        foreach ($rows as $row) {
            $row['received_at'] = (new \DateTimeImmutable($row['received_at'], $timezone))->format(\DATE_ATOM);
            $result = json_decode($row['result'] ?? 'null', true, flags: \JSON_THROW_ON_ERROR);
            $total = ($result['errors'] ?? 0) + ($result['unlinked'] ?? 0) + ($result['missing'] ?? 0);
            $status = match (true) {
                isset($result['error']) => 'failed',
                $total > 0 => 'completed_with_errors',
                null !== $result => 'completed',
                $row['parts_received'] < $row['parts_total'] => 'receiving',
                null !== $row['queued_at'] => 'queued',
                default => 'stored',
            };
            unset($row['queued_at']);
            $row['status'] = $status;
            $row['result'] = null === $result || isset($result['error']) ? null : array_intersect_key($result, array_flip([
                'applied', 'cancelled', 'created', 'duplicates', 'errors', 'skipped', 'unlinked', 'matched',
                'updated', 'deactivated', 'restored', 'stale', 'conflicts', 'missing',
            ]));
            if (null !== $id) {
                if ($errorsOnly) {
                    $issues = $result['issues'] ?? [];
                    if (isset($result['error'])) {
                        $issues = [['part' => null, 'document' => null, 'code' => $result['code'] ?? 'import_failed']];
                        $total = 1;
                    }

                    return ['package_id' => $row['package_id'], 'status' => $status, 'total' => $total,
                        'truncated' => $total > \count($issues), 'items' => $issues];
                }

                return $row;
            }
            $items[] = $row;
        }
        if (null !== $id) {
            throw new OneCApiException(404, 'import_not_found', 'Загрузка не найдена.');
        }

        return ['page' => $page, 'has_more' => \count($items) > self::PAGE_SIZE, 'items' => \array_slice($items, 0, self::PAGE_SIZE)];
    }
}
