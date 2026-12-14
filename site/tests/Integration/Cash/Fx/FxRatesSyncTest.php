<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Fx;

use App\Cash\Application\Fx\SyncFxRatesAction;
use App\Cash\Facade\CashFacade;
use App\Tests\Support\Cash\CbrXml;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FxRatesSyncTest extends IntegrationTestCase
{
    private const TODAY = '2026-12-13';

    private MockHttpClient $http;

    /** @var list<string> запрошенные у ЦБ диапазоны: «с по» */
    private array $askedRanges = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->http = self::getContainer()->get('cash.cbr.http_client');
    }

    public function testFirstRunLoadsHistoryAndRepeatAsksOnlyForTheTail(): void
    {
        $this->cbrAnswers([
            'R01235' => [['11.12.2026', '1', '82,5000', '82,5'], ['12.12.2026', '1', '82,7937', '82,7937']],
            'R01239' => [['12.12.2026', '1', '96,1000', '96,1']],
            'R01335' => [['12.12.2026', '100', '18,1333', '0,181333']],
        ]);

        self::assertTrue($this->sync());

        self::assertSame(
            ['EUR 2026-12-12 96.10000000', 'KZT 2026-12-12 0.18133300', 'USD 2026-12-11 82.50000000', 'USD 2026-12-12 82.79370000'],
            $this->storedRates(),
        );
        // Диапазон — по завтрашний день: курс на завтра ЦБ устанавливает сегодня.
        self::assertSame(['01/01/2020 14/12/2026', '01/01/2020 14/12/2026', '01/01/2020 14/12/2026'], $this->takeAskedRanges());

        self::assertTrue($this->sync());

        // Повтор не плодит строки и запрашивает хвост с последнего загруженного дня, а не всю историю.
        self::assertCount(4, $this->storedRates());
        self::assertSame(['12/12/2026 14/12/2026', '12/12/2026 14/12/2026', '12/12/2026 14/12/2026'], $this->takeAskedRanges());
    }

    public function testUnavailableCbrIsNotAFailureWhileRatesAreFresh(): void
    {
        // Ровно 14 дней: столько длятся новогодние каникулы без нового курса.
        $this->seed('2026-11-29');
        $this->http->setResponseFactory(static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));

        self::assertTrue($this->sync());
        self::assertCount(3, $this->storedRates());
    }

    public function testRatesOlderThanTwoWeeksAreAFailure(): void
    {
        $this->seed('2026-11-28');
        $this->http->setResponseFactory(static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));

        self::assertFalse($this->sync());
    }

    public function testNoRatesAtAllIsAFailureEvenWhenCbrIsOnlyUnavailable(): void
    {
        // Пустая таблица и недоступный ЦБ: отчёт в рублях строить не из чего. Без ошибки сервер,
        // с которого ЦБ не открывается вовсе, молчал бы вечно — устаревание отсутствующих курсов не проверить.
        $this->http->setResponseFactory(static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));

        self::assertFalse($this->sync());
        self::assertSame([], $this->storedRates());
    }

    public function testUnreadableAnswerIsAFailureAndOtherCurrenciesAreStillLoaded(): void
    {
        // Курс доллара свежий: провал — именно из-за нечитаемого ответа, а не из-за устаревших курсов.
        $this->connection->insert('fx_rate', ['currency' => 'USD', 'rate_date' => '2026-12-12', 'rate' => '80']);
        $this->cbrAnswers([
            'R01235' => '<?xml version="1.0" encoding="windows-1251"?><Error>Bad request</Error>',
            'R01239' => [['12.12.2026', '1', '96,1000', '96,1']],
            'R01335' => [['12.12.2026', '100', '18,1333', '0,181333']],
        ]);

        self::assertFalse($this->sync());
        self::assertSame(['EUR 2026-12-12 96.10000000', 'KZT 2026-12-12 0.18133300', 'USD 2026-12-12 80.00000000'], $this->storedRates());
    }

    public function testMaintenancePageInsteadOfXmlIsNotAFailureWhileRatesAreFresh(): void
    {
        $this->connection->insert('fx_rate', ['currency' => 'USD', 'rate_date' => '2026-12-12', 'rate' => '80']);
        $this->cbrAnswers([
            'R01235' => '<html><body>Technical works',
            'R01239' => [['12.12.2026', '1', '96,1000', '96,1']],
            'R01335' => [['12.12.2026', '100', '18,1333', '0,181333']],
        ]);

        // Заглушка пройдёт сама: повтор — следующий запуск, затянувшуюся поймает проверка устаревания.
        self::assertTrue($this->sync());
        self::assertSame(['EUR 2026-12-12 96.10000000', 'KZT 2026-12-12 0.18133300', 'USD 2026-12-12 80.00000000'], $this->storedRates());
    }

    public function testFacadeGivesTheRateInForceOverAWeekend(): void
    {
        foreach (['2026-11-28' => '78.1', '2026-12-05' => '83.3782', '2026-12-08' => '83.2502'] as $date => $rate) {
            $this->connection->insert('fx_rate', ['currency' => 'USD', 'rate_date' => $date, 'rate' => $rate]);
        }

        // Период целиком в выходных: действует курс, установленный до его начала.
        $table = self::getContainer()->get(CashFacade::class)->getFxRateTable(['USD', 'EUR'], new \DateTimeImmutable('2026-12-06'), new \DateTimeImmutable('2026-12-07'));

        self::assertSame('83.37820000', $table->rateOn('USD', new \DateTimeImmutable('2026-12-06')));
        self::assertSame('83.37820000', $table->rateOn('USD', new \DateTimeImmutable('2026-12-07')));
        self::assertNull($table->rateOn('EUR', new \DateTimeImmutable('2026-12-07')));
    }

    private function sync(): bool
    {
        return (self::getContainer()->get(SyncFxRatesAction::class))(new \DateTimeImmutable(self::TODAY.' 12:17:00'));
    }

    /**
     * Как ЦБ: отдаёт только записи запрошенного диапазона. Строка вместо записей — тело ответа как есть.
     *
     * @param array<string, string|list<array{string, string, string, string}>> $answerByCode по коду валюты ЦБ
     */
    private function cbrAnswers(array $answerByCode): void
    {
        $this->http->setResponseFactory(function (string $method, string $url) use ($answerByCode): MockResponse {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $code = $query['VAL_NM_RQ'] ?? null;
            self::assertIsString($code);
            self::assertIsString($query['date_req1'] ?? null);
            self::assertIsString($query['date_req2'] ?? null);
            $this->askedRanges[] = $query['date_req1'].' '.$query['date_req2'];

            $answer = $answerByCode[$code];
            if (\is_string($answer)) {
                return new MockResponse($answer);
            }
            $day = static function (string $date, string $format): string {
                $parsed = \DateTimeImmutable::createFromFormat($format, $date);
                self::assertNotFalse($parsed);

                return $parsed->format('Y-m-d');
            };
            $from = $day($query['date_req1'], 'd/m/Y');
            $to = $day($query['date_req2'], 'd/m/Y');

            return new MockResponse(CbrXml::valCurs($code, array_values(array_filter(
                $answer,
                static fn (array $record): bool => $day($record[0], 'd.m.Y') >= $from && $day($record[0], 'd.m.Y') <= $to,
            ))));
        });
    }

    /**
     * @return list<string>
     */
    private function takeAskedRanges(): array
    {
        $ranges = $this->askedRanges;
        $this->askedRanges = [];

        return $ranges;
    }

    private function seed(string $date): void
    {
        foreach (['USD', 'EUR', 'KZT'] as $currency) {
            $this->connection->insert('fx_rate', ['currency' => $currency, 'rate_date' => $date, 'rate' => '80']);
        }
    }

    /**
     * @return list<string>
     */
    private function storedRates(): array
    {
        /** @var list<string> $rates */
        $rates = $this->connection->fetchFirstColumn("SELECT currency || ' ' || rate_date || ' ' || rate FROM fx_rate ORDER BY currency, rate_date");

        return $rates;
    }
}
