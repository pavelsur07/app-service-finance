<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Query;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutState;
use App\MarketplaceEconomics\Domain\SelfBuyoutPurpose;
use App\MarketplaceEconomics\Entity\SelfBuyout;
use App\Shared\Enum\AuditLogAction;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\ClockInterface;

/**
 * Журнал изменений отметок самовыкупа в общем `audit_log` (`entity_class` = {@see SelfBuyout}): кто, когда, что.
 * Пишется DBAL в транзакции вызывающего Action — откат записи откатывает и журнал. `diff` — поле → [было, стало];
 * товар и дата есть в каждой записи (у изменения — одинаковые было и стало), неизменившиеся поля не пишутся.
 */
final readonly class SelfBuyoutAudit
{
    public const ENTITY_CLASS = SelfBuyout::class;
    private const CHUNK = 500;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Запись журнала для нового значения; `null` — значение не изменилось (повтор пакета журнал не пишет).
     *
     * @return array{action: AuditLogAction, diff: array<string, array{0: mixed, 1: mixed}>}|null
     */
    public static function change(?SelfBuyoutState $old, SelfBuyoutInput $new): ?array
    {
        $after = ['quantity' => $new->quantity, 'agent_fee_minor' => $new->agentFeeMinor, 'goods_returned' => $new->goodsReturned, 'sale_price_minor' => $new->salePriceMinor, 'purpose' => ($new->purpose ?? SelfBuyoutPurpose::PROMOTION)->value];
        $key = ['listing_id' => $new->listingId, 'buyout_date' => $new->date->format('Y-m-d')];
        if (null === $old) {
            // цена не указана — поля в записи нет
            $after = array_filter($after, static fn (mixed $v): bool => null !== $v);

            return ['action' => AuditLogAction::CREATE, 'diff' => array_map(static fn (mixed $v): array => [null, $v], [...$key, ...$after])];
        }
        $before = ['quantity' => $old->quantity, 'agent_fee_minor' => $old->agentFeeMinor, 'goods_returned' => $old->goodsReturned, 'sale_price_minor' => $old->salePriceMinor, 'purpose' => $old->purpose->value];
        $diff = [];
        foreach ($after as $field => $value) {
            if ($before[$field] !== $value) {
                $diff[$field] = [$before[$field], $value];
            }
        }
        if ([] === $diff) {
            return null;
        }

        return ['action' => AuditLogAction::UPDATE, 'diff' => [...array_map(static fn (string $v): array => [$v, $v], $key), ...$diff]];
    }

    /** @return array<string, array{0: mixed, 1: mixed}> */
    public static function deleted(SelfBuyoutState $old): array
    {
        return array_map(static fn (mixed $v): array => [$v, null], array_filter([
            'listing_id' => $old->listingId, 'buyout_date' => $old->date,
            'quantity' => $old->quantity, 'agent_fee_minor' => $old->agentFeeMinor, 'goods_returned' => $old->goodsReturned,
            'sale_price_minor' => $old->salePriceMinor, 'purpose' => $old->purpose->value,
        ], static fn (mixed $v): bool => null !== $v));
    }

    /**
     * @param list<array{id: string, action: AuditLogAction, diff: array<string, array{0: mixed, 1: mixed}>}> $entries
     */
    public function record(string $companyId, array $entries, ?string $actorId): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        foreach (array_chunk($entries, self::CHUNK) as $chunk) {
            $rows = $params = [];
            foreach ($chunk as $entry) {
                $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
                array_push($params, Uuid::uuid7()->toString(), $companyId, self::ENTITY_CLASS, $entry['id'], $entry['action']->value,
                    json_encode($entry['diff'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), $actorId, $now);
            }
            $this->connection->executeStatement(
                'INSERT INTO audit_log (id, company_id, entity_class, entity_id, action, diff, actor_user_id, created_at) VALUES '.implode(', ', $rows),
                $params,
            );
        }
    }

    /** Журнал отметок компании, новые сверху, под Pagerfanta. */
    public function historyQuery(string $companyId): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('id::text AS id', 'entity_id', 'action', 'diff::text AS diff', 'actor_user_id::text AS actor_user_id', 'created_at')
            ->from('audit_log')
            ->where('company_id = :company')
            ->andWhere('entity_class = :class')
            ->orderBy('created_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setParameters(['company' => $companyId, 'class' => self::ENTITY_CLASS]);
    }
}
