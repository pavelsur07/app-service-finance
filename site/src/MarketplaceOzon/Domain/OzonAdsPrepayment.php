<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Domain;

use App\MarketplaceOperations\Enum\OperationKind;
use App\Shared\Domain\ValueObject\Money;

/**
 * Реклама Ozon из предоплаты (`docs/tasks/ozon-cpo-orders/stages/stage-9.md`). Пополнение предоплаты — by-day тип 33
 * («Рекламные услуги», 1–3 числа месяца) — аванс, а не расход: справочно. Расход — `prepaymentSpent` кампании за день
 * из отчёта расходов Performance (`ozon.ads.expense`), вид — по виду кампании из снимка (`ozon.ads.campaigns`).
 * Сверено на 78f0cc9f: Σ пополнений за сентябрь–ноябрь = Σ `prepaymentSpent` месяца до копейки.
 */
final class OzonAdsPrepayment
{
    public const EXPENSE_RESOURCE = 'ozon.ads.expense';
    public const CAMPAIGNS_RESOURCE = 'ozon.ads.campaigns';
    public const TOP_UP_SOURCE_TYPE = 'ozon:service:33';
    public const SOURCE_TYPE_PREFIX = 'ozon:ads:prepayment:';
    public const UNKNOWN_CAMPAIGN = 'unknown';

    /** Вид кампании Ozon → вид канона; остальные виды (баннеры, видео) решает администратор. */
    private const KINDS = [
        'SKU' => OperationKind::ADS_CPC,
        'SEARCH_PROMO' => OperationKind::ADS_PAY_PER_ORDER,
        'ALL_SKU_PROMO' => OperationKind::ADS_PAY_PER_ORDER,
    ];

    /**
     * Расход из предоплаты по строкам отчёта расходов дня.
     *
     * @param iterable<string, array<string, mixed>> $expenseRows source_key => строка
     * @param array<string, string> $campaignTypes id кампании => advObjectType
     *
     * @return list<AccrualComponent> списания (< 0) без SKU
     */
    public static function components(iterable $expenseRows, array $campaignTypes): array
    {
        $out = [];
        foreach ($expenseRows as $sourceKey => $row) {
            $minor = self::minor($row['prepaymentSpent'] ?? null);
            if (null === $minor || $minor <= 0) {
                continue;
            }
            $type = $campaignTypes[trim((string) ($row['id'] ?? ''))] ?? self::UNKNOWN_CAMPAIGN;
            $out[] = new AccrualComponent(self::SOURCE_TYPE_PREFIX.$type, Money::fromMinor(-$minor, 'RUB'), (string) $sourceKey, null, null, self::KINDS[$type] ?? null);
        }

        return $out;
    }

    /** Число Ozon строкой («10357,36», «1 152,19») или числом → копейки. */
    public static function minor(mixed $value): ?int
    {
        $normalized = str_replace([' ', "\u{00A0}", "\u{202F}", ','], ['', '', '', '.'], trim((string) (\is_scalar($value) ? $value : '')));

        return is_numeric($normalized) ? (int) round((float) $normalized * 100) : null;
    }
}
