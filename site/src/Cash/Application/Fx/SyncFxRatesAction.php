<?php

declare(strict_types=1);

namespace App\Cash\Application\Fx;

use App\Cash\Exception\CbrContractViolationException;
use App\Cash\Exception\CbrUnavailableException;
use App\Cash\Infrastructure\Cbr\CbrRateClient;
use App\Cash\Infrastructure\Query\FxRateStore;
use Psr\Log\LoggerInterface;

/**
 * Догружает курсы ЦБ РФ в `fx_rate`: по каждой валюте — с последнего загруженного дня по завтра,
 * первый раз — всю историю. HTTP идёт вне транзакции, запись — один идемпотентный оператор на
 * валюту, поэтому повтор и одновременный запуск безопасны.
 */
final readonly class SyncFxRatesAction
{
    /** Раньше этой даты курсов нет: отчёт в рублях за более ранний период не строится. */
    public const HISTORY_START = '2020-01-01';

    /** Новогодние каникулы — до 12 дней без нового курса (29.12.2024 → 10.01.2025). */
    private const STALE_AFTER_DAYS = 14;

    public function __construct(
        private CbrRateClient $client,
        private FxRateStore $store,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool `false` — нужен человек: ответ ЦБ не по контракту, курсов валюты нет вовсе или они устарели
     */
    public function __invoke(\DateTimeImmutable $today): bool
    {
        $today = $today->setTime(0, 0);
        // Курс на завтра ЦБ устанавливает сегодня после обеда: к полуночи он уже в таблице.
        $tomorrow = $today->modify('+1 day');
        $latest = $this->store->latestDates();
        $unreadable = [];

        // Валюты независимы: сбой одной не мешает загрузить остальные.
        foreach (array_keys(CbrRateClient::CODES) as $currency) {
            try {
                $rates = $this->client->fetch($currency, new \DateTimeImmutable($latest[$currency] ?? self::HISTORY_START), $tomorrow);
            } catch (CbrUnavailableException) {
                // Ожидаемо, клиент записал warning; повтор — следующий запуск cron.
                continue;
            } catch (CbrContractViolationException $e) {
                $unreadable[$currency] = $e->getMessage();

                continue;
            }
            $this->store->upsert($currency, $rates);
        }

        $latest = $this->store->latestDates();
        $freshFrom = $today->modify(sprintf('-%d days', self::STALE_AFTER_DAYS))->format('Y-m-d');
        $stale = [];
        foreach (array_keys(CbrRateClient::CODES) as $currency) {
            // Курсов нет вовсе — тоже устаревание: иначе сервер, с которого ЦБ не открывается, молчал бы вечно.
            if (($latest[$currency] ?? '') < $freshFrom) {
                $stale[$currency] = $latest[$currency] ?? null;
            }
        }

        if ([] !== $unreadable || [] !== $stale) {
            // Один агрегированный error со стабильным текстом: чинится само следующей удачной
            // загрузкой (устаревшие курсы) либо правкой клиента (ответ не по контракту).
            $this->logger->error('FX rates sync needs attention.', ['unreadable' => $unreadable, 'stale' => $stale]);

            return false;
        }

        $this->logger->info('FX rates synced.', ['latest' => $latest]);

        return true;
    }
}
