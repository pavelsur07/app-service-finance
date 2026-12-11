<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AiCategorization;

use App\Cash\Application\DTO\CashCategorizationCategory;
use App\Cash\Application\DTO\CashCategorizationOperation;
use App\Cash\Infrastructure\Query\CashCategorizationQuery;

/**
 * Вход задачи `categorize_transactions` на пачку операций: справочник, операции, примеры и история контрагентов.
 */
final readonly class CashCategorizationBatchPayload
{
    /** Примеры разнесения компании на пачку (контракт — до 50): по три на операцию, за год. */
    private const EXAMPLES_PER_OPERATION = 3;
    private const EXAMPLES_PER_BATCH = 30;
    private const EXAMPLES_DAYS = 365;
    /** История контрагента у операции (контракт — до 3 статей), за то же окно, что примеры. */
    private const HISTORY_PER_OPERATION = 3;

    public function __construct(private CashCategorizationQuery $query, private CashCategorizationPayloadMapper $mapper)
    {
    }

    /**
     * @param list<CashCategorizationCategory> $categories
     * @param list<CashCategorizationOperation> $batch
     * @param list<string> $excludeIds операции, чьи статьи нельзя показывать модели (перепроверка вслепую)
     *
     * @return array<string, mixed>
     */
    public function build(string $companyId, array $categories, array $batch, \DateTimeImmutable $now, array $excludeIds = []): array
    {
        $ids = array_map(static fn (CashCategorizationOperation $o): string => $o->id, $batch);
        $categoryIds = array_map(static fn (CashCategorizationCategory $c): string => $c->id, $categories);
        $since = $now->modify(sprintf('-%d days', self::EXAMPLES_DAYS))->setTime(0, 0);

        return $this->mapper->payload(
            $categories,
            $batch,
            $this->query->findExamplesFor($companyId, $ids, $since, self::EXAMPLES_PER_OPERATION, self::EXAMPLES_PER_BATCH, $excludeIds),
            $this->query->findCounterpartyHistoryFor($companyId, $ids, $categoryIds, $since, self::HISTORY_PER_OPERATION, $excludeIds),
        );
    }
}
