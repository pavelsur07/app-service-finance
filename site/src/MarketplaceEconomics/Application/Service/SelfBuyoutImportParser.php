<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Service;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutFileRow;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutPreviewRow;
use App\Shared\Domain\ValueObject\Money;

/**
 * Предпросмотр файла отметок: разбор значений, сопоставление товара, ошибки по строкам. Ничего не пишет —
 * исправные строки остров отправляет на сохранение с найденными листингами.
 */
final readonly class SelfBuyoutImportParser
{
    private const CHANNELS = [
        'ozon' => 'ozon', 'озон' => 'ozon',
        'wb' => 'wildberries', 'wildberries' => 'wildberries', 'вб' => 'wildberries', 'вайлдберриз' => 'wildberries',
    ];
    private const YES = ['', 'да', 'yes', '1', 'true', '+', 'вернулся'];
    private const NO = ['нет', 'no', '0', 'false', '-', 'не вернулся'];

    public function __construct(private SelfBuyoutListings $listings)
    {
    }

    /**
     * @param list<SelfBuyoutFileRow> $rows
     *
     * @return list<SelfBuyoutPreviewRow>
     */
    public function parse(string $companyId, array $rows, \DateTimeImmutable $today): array
    {
        $parsed = $articles = [];
        foreach ($rows as $row) {
            $channel = self::CHANNELS[mb_strtolower(trim($row->channel))] ?? null;
            $parsed[] = [$row, $channel];
            $articles[] = ['article' => $row->article, 'channel' => $channel];
        }
        $resolved = $this->listings->resolve($companyId, $articles);

        $result = $seen = [];
        foreach ($parsed as [$row, $channel]) {
            $date = self::date($row->date);
            $quantity = 1 === preg_match('/^\d{1,6}$/', $row->quantity) ? (int) $row->quantity : null;
            $fee = self::fee($row->agentFee);
            $returned = mb_strtolower(trim($row->goodsReturned));
            $listing = $resolved[SelfBuyoutListings::key($row->article, $channel)] ?? null;
            $error = match (true) {
                '' === trim($row->article) => 'Не указан артикул.',
                '' !== trim($row->channel) && null === $channel => sprintf('Маркетплейс «%s» неизвестен — укажите Ozon или WB.', $row->channel),
                \is_string($listing) => $listing,
                null === $date => sprintf('Дата «%s» не распознана — нужен формат ДД.ММ.ГГГГ.', $row->date),
                $date > $today->format('Y-m-d') => sprintf('Дата %s — в будущем.', $row->date),
                null === $quantity || $quantity < 1 || $quantity > SelfBuyoutInput::MAX_QUANTITY => sprintf('Штук — целое число от 1 до %d.', SelfBuyoutInput::MAX_QUANTITY),
                null === $fee => sprintf('Вознаграждение «%s» — сумма в рублях, например 1500 или 1500,50.', $row->agentFee),
                !\in_array($returned, [...self::YES, ...self::NO], true) => 'Товар вернулся — «да» или «нет».',
                default => null,
            };
            $meta = \is_string($listing) ? null : $listing;
            if (null === $error && null !== $meta) {
                $key = $meta->id.'|'.$date;
                if (isset($seen[$key])) {
                    $error = sprintf('Повтор строки %d: этот товар за эту дату уже есть.', $seen[$key]);
                }
                $seen[$key] ??= $row->rowNumber;
            }
            $result[] = new SelfBuyoutPreviewRow($row->rowNumber, $row->article, $date, $meta, $quantity, $fee, !\in_array($returned, self::NO, true), $error);
        }

        return $result;
    }

    private static function date(string $value): ?string
    {
        // ячейка-дата без формата: серийный номер Excel, дни от 30.12.1899 (40000 — 2009 год, 60000 — 2064)
        if (1 === preg_match('/^\d{5}$/', trim($value)) && (int) $value >= 40000 && (int) $value <= 60000) {
            return (new \DateTimeImmutable('1899-12-30'))->modify('+'.(int) $value.' days')->format('Y-m-d');
        }
        foreach (['!Y-m-d', '!d.m.Y', '!d.m.y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, trim($value));
            if (false !== $date && $date->format(ltrim($format, '!')) === trim($value)) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    /** Рубли текстом → копейки; пусто — 0; не сумма или вне границ — null. */
    private static function fee(string $value): ?int
    {
        $value = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($value));
        if ('' === $value) {
            return 0;
        }
        // не больше 99 999 999,99 ₽ — как у записи (`SaveSelfBuyoutsRequest`)
        if (1 !== preg_match('/^\d{1,8}(\.\d{1,2})?$/', $value)) {
            return null;
        }
        $minor = Money::fromString($value, 'RUB')->amountMinor();

        return $minor <= SelfBuyoutInput::MAX_AGENT_FEE_MINOR ? $minor : null;
    }
}
