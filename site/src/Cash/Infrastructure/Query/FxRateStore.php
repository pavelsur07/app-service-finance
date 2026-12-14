<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\DTO\FxRateTable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Курсы ЦБ РФ (`fx_rate`): рублей за единицу валюты на дату установления курса.
 * Справочник общий для всех компаний — данных компаний в таблице нет, поэтому запросы без компании.
 */
final readonly class FxRateStore
{
    public function __construct(private Connection $db)
    {
    }

    /**
     * Один оператор — атомарно и идемпотентно: повтор тех же дат не добавляет строк.
     * ponytail: до ~21 тыс. дат на вызов (предел 65535 параметров), это 80 лет курсов; порции — если понадобится больше.
     *
     * @param array<string, string> $ratesByDate `Y-m-d` → рублей за единицу
     */
    public function upsert(string $currency, array $ratesByDate): void
    {
        if ([] === $ratesByDate) {
            return;
        }

        $params = [];
        foreach ($ratesByDate as $date => $rate) {
            array_push($params, $currency, $date, $rate);
        }

        $this->db->executeStatement(
            'INSERT INTO fx_rate (currency, rate_date, rate) VALUES '.implode(', ', array_fill(0, \count($ratesByDate), '(?, ?, ?)'))
            .' ON CONFLICT (currency, rate_date) DO UPDATE SET rate = EXCLUDED.rate',
            $params,
        );
    }

    /**
     * @return array<string, string> валюта → `Y-m-d` последнего загруженного курса
     */
    public function latestDates(): array
    {
        /** @var array<string, string> $latest */
        $latest = $this->db->fetchAllKeyValue('SELECT currency, MAX(rate_date)::text FROM fx_rate GROUP BY currency');

        return $latest;
    }

    /**
     * Курсы, действующие в периоде: установленные в нём и последний установленный до его начала
     * (в выходные и праздники действует прежний курс).
     *
     * @param list<string> $currencies
     */
    public function ratesInForce(array $currencies, \DateTimeImmutable $from, \DateTimeImmutable $to): FxRateTable
    {
        if ([] === $currencies) {
            return new FxRateTable([]);
        }

        $rows = $this->db->fetchAllAssociative(
            'SELECT r.currency, r.rate_date::text AS rate_date, r.rate
             FROM fx_rate r
             WHERE r.currency IN (:currencies)
               AND r.rate_date <= CAST(:to AS date)
               AND r.rate_date >= COALESCE(
                   (SELECT MAX(p.rate_date) FROM fx_rate p WHERE p.currency = r.currency AND p.rate_date <= CAST(:from AS date)),
                   CAST(:from AS date)
               )
             ORDER BY r.currency, r.rate_date',
            ['currencies' => $currencies, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
            ['currencies' => ArrayParameterType::STRING],
        );

        $rates = [];
        foreach ($rows as $row) {
            $rates[(string) $row['currency']][(string) $row['rate_date']] = (string) $row['rate'];
        }

        return new FxRateTable($rates);
    }
}
