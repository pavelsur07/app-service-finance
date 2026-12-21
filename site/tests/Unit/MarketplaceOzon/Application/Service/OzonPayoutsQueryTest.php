<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceOzon\Application\Service;

use App\MarketplaceOzon\Application\Service\OzonPayoutsQuery;
use App\MarketplaceRawFacts\Application\DTO\SourcePeriod;
use App\MarketplaceRawFacts\Application\DTO\SourcePeriodFact;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;
use PHPUnit\Framework\TestCase;

final class OzonPayoutsQueryTest extends TestCase
{
    private const COMPANY = '11111111-1111-1111-1111-000000000001';

    public function testBalanceOnDateIgnoresLaterDays(): void
    {
        $query = new OzonPayoutsQuery(self::facts([
            'cab-a' => [
                '2026-12-01' => self::day(0, 1000, []),
                '2026-12-02' => self::day(1000, 0, [-1000]),
                '2026-12-03' => self::day(0, 300, []),
                '2026-12-04' => self::day(300, 0, [-300]), // после выбранной даты
            ],
        ]));

        $cabinets = $query->onDate(self::COMPANY, new \DateTimeImmutable('2026-12-03'), 90);

        self::assertCount(1, $cabinets);
        $c = $cabinets[0];
        self::assertSame('cab-a', $c->connectionRef);
        self::assertSame(['2026-12-01', '2026-12-04'], [$c->firstDay->format('Y-m-d'), $c->lastDay->format('Y-m-d')], 'загруженные дни — все, не только окно');
        self::assertNotNull($c->history);
        self::assertSame('2026-12-03', $c->history->asOf->format('Y-m-d'));
        self::assertSame(30000, $c->history->debtMinor, 'остаток на конец выбранного дня');
        self::assertSame(['2026-12-02'], array_map(static fn ($p): string => $p->date->format('Y-m-d'), $c->history->payouts), 'выплата после даты не видна');
    }

    public function testCabinetWithoutDayOnDateHasNoHistory(): void
    {
        $query = new OzonPayoutsQuery(self::facts([
            'cab-a' => ['2026-12-01' => self::day(0, 1000, []), '2026-12-03' => self::day(0, 5, [])],
            'cab-b' => ['2026-12-01' => self::day(0, 700, [])],
            'cab-c' => ['2026-12-01' => self::day(0, 9, []), '2026-12-02' => ['total' => ['closing_balance' => null]]], // день есть, остатка нет
            'cab-d' => ['2026-12-02' => self::day(0, 42, [])],
        ]));

        $cabinets = $query->onDate(self::COMPANY, new \DateTimeImmutable('2026-12-02'), 90);

        self::assertSame(['cab-a', 'cab-b', 'cab-c', 'cab-d'], array_map(static fn ($c): string => $c->connectionRef, $cabinets));
        foreach (\array_slice($cabinets, 0, 3) as $c) {
            self::assertNull($c->history, $c->connectionRef.': на 02.12 остатка нет — соседний день не подставляется');
        }
        self::assertSame(4200, $cabinets[3]->history?->debtMinor, 'соседний кабинет с данными на дату — свой остаток');
        self::assertSame('2026-12-03', $cabinets[0]->lastDay->format('Y-m-d'));
    }

    public function testWindowEndsOnDateAndSpansWindowDays(): void
    {
        /** @var \ArrayObject<int, array{0: string, 1: string}> $ranges */
        $ranges = new \ArrayObject();
        $facts = self::facts(['cab-a' => ['2026-09-03' => self::day(0, 1, [-1]), '2026-09-05' => self::day(0, 2, [-2]), '2026-12-02' => self::day(0, 3, [])]], $ranges);

        $c = (new OzonPayoutsQuery($facts))->onDate(self::COMPANY, new \DateTimeImmutable('2026-12-02'), 90)[0];

        self::assertSame([['2026-09-04', '2026-12-02']], $ranges->getArrayCopy(), 'окно — 90 дней по выбранную дату включительно, один запрос');
        self::assertNotNull($c->history);
        self::assertSame(['2026-09-05'], array_map(static fn ($p): string => $p->date->format('Y-m-d'), $c->history->payouts), 'день до окна не читается');
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $days кабинет → день → ответ Ozon
     * @param \ArrayObject<int, array{0: string, 1: string}>|null $ranges запрошенные диапазоны дней
     */
    private static function facts(array $days, ?\ArrayObject $ranges = null): MarketplaceRawFactsFacadeInterface
    {
        return new class($days, $ranges ?? new \ArrayObject()) implements MarketplaceRawFactsFacadeInterface {
            /**
             * @param array<string, array<string, array<string, mixed>>> $days
             * @param \ArrayObject<int, array{0: string, 1: string}> $ranges
             */
            public function __construct(private readonly array $days, private readonly \ArrayObject $ranges)
            {
            }

            public function periods(string $resourceType, ?string $companyId = null): array
            {
                $periods = [];
                foreach ($this->days as $ref => $byDay) {
                    foreach (array_keys($byDay) as $day) {
                        $periods[] = new SourcePeriod((string) $companyId, $ref, $day, 1);
                    }
                }

                return $periods;
            }

            public function activeFacts(string $companyId, string $connectionRef, string $resourceType, string $periodKey): array
            {
                return [];
            }

            public function activeFactsInRange(string $companyId, string $resourceType, string $fromKey, string $toKey): array
            {
                $this->ranges[] = [$fromKey, $toKey];
                $facts = [];
                foreach ($this->days as $ref => $byDay) {
                    foreach ($byDay as $day => $payload) {
                        if ($day >= $fromKey && $day <= $toKey) {
                            $facts[] = new SourcePeriodFact($ref, $day, 'ozon:finance-balance', $payload);
                        }
                    }
                }

                return $facts;
            }

            public function latestReferenceFacts(string $resourceType): array
            {
                return [];
            }
        };
    }

    /**
     * @param list<float|int> $payments
     *
     * @return array<string, mixed>
     */
    private static function day(float|int $opening, float|int $closing, array $payments): array
    {
        return ['total' => [
            'opening_balance' => ['currency_code' => 'RUB', 'value' => $opening],
            'closing_balance' => ['currency_code' => 'RUB', 'value' => $closing],
            'payments' => array_map(static fn (float|int $v): array => ['currency_code' => 'RUB', 'value' => $v], $payments),
        ]];
    }
}
