<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Infrastructure\Cbr;

use App\Cash\Exception\CbrContractViolationException;
use App\Cash\Exception\CbrUnavailableException;
use App\Cash\Infrastructure\Cbr\CbrRateClient;
use App\Tests\Support\Cash\CbrXml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CbrRateClientTest extends TestCase
{
    private const URL = 'https://cbr.example.test/XML_dynamic.asp';

    public function testReadsRatePerUnitAndAsksForTheRange(): void
    {
        $requested = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = [$method, $url];

            // Тенге ЦБ котирует за 100 единиц: в учёт идёт курс за одну.
            return new MockResponse(CbrXml::valCurs('R01335', [
                ['02.12.2026', '100', '18,1734', '0,181734'],
                ['01.12.2026', '100', '17,9794', '0,179794'],
            ]));
        });

        $rates = $this->client($http)->fetch('KZT', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-13'));

        self::assertSame(['2026-12-01' => '0.179794', '2026-12-02' => '0.181734'], $rates);
        self::assertCount(1, $requested);
        [$method, $url] = $requested[0];
        self::assertSame('GET', $method);
        self::assertStringStartsWith(self::URL.'?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertSame(['date_req1' => '01/12/2026', 'date_req2' => '13/12/2026', 'VAL_NM_RQ' => 'R01335'], $query);
    }

    public function testRepeatedRecordWithTheSameRateIsNotAViolation(): void
    {
        $http = new MockHttpClient(new MockResponse(CbrXml::valCurs('R01235', [
            ['01.12.2026', '1', '82,3692', '82,3692'],
            ['01.12.2026', '1', '82,3692', '82,36920'],
        ])));

        $rates = $this->client($http)->fetch('USD', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-13'));

        self::assertSame(['2026-12-01'], array_keys($rates));
    }

    public function testRangeWithoutBusinessDaysIsEmpty(): void
    {
        $http = new MockHttpClient(new MockResponse(CbrXml::valCurs('R01235', [])));

        self::assertSame([], $this->client($http)->fetch('USD', new \DateTimeImmutable('2026-12-13'), new \DateTimeImmutable('2026-12-13')));
    }

    public function testErrorStatusIsUnavailable(): void
    {
        $http = new MockHttpClient(new MockResponse('Service Unavailable', ['http_code' => 503]));

        $this->expectException(CbrUnavailableException::class);
        $this->client($http)->fetch('USD', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-13'));
    }

    public function testTransportErrorIsUnavailable(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['error' => 'Connection timed out']));

        $this->expectException(CbrUnavailableException::class);
        $this->client($http)->fetch('USD', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-13'));
    }

    /** Заглушка «технические работы» или пустое тело при 200 — тот же временный сбой, что и 503: повтор по расписанию. */
    #[DataProvider('notXmlBodies')]
    public function testAnswerThatIsNotXmlIsUnavailable(string $body): void
    {
        $http = new MockHttpClient(new MockResponse($body));

        $this->expectException(CbrUnavailableException::class);
        $this->client($http)->fetch('USD', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-13'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notXmlBodies(): iterable
    {
        yield 'заглушка HTML' => ['<html><body>Technical works'];
        yield 'пустой ответ' => [''];
    }

    #[DataProvider('unreadableBodies')]
    public function testUnreadableAnswerIsAContractViolation(string $body): void
    {
        $http = new MockHttpClient(new MockResponse($body));

        $this->expectException(CbrContractViolationException::class);
        $this->client($http)->fetch('USD', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-13'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableBodies(): iterable
    {
        yield 'другой документ' => ['<?xml version="1.0" encoding="windows-1251"?><Error>Bad request</Error>'];
        yield 'курс другой валюты' => [CbrXml::valCurs('R01239', [['01.12.2026', '1', '96,1000', '96,1']])];
        yield 'запись без курса за единицу' => ['<?xml version="1.0" encoding="windows-1251"?><ValCurs ID="R01235"><Record Date="01.12.2026" Id="R01235"><Nominal>1</Nominal><Value>82,3692</Value></Record></ValCurs>'];
        yield 'курс не число' => [CbrXml::valCurs('R01235', [['01.12.2026', '1', '82,3692', 'n/a']])];
        yield 'нулевой курс' => [CbrXml::valCurs('R01235', [['01.12.2026', '1', '0,0000', '0']])];
        yield 'запись позже запрошенного диапазона' => [CbrXml::valCurs('R01235', [['14.12.2026', '1', '82,3692', '82,3692']])];
        yield 'запись раньше запрошенного диапазона' => [CbrXml::valCurs('R01235', [['30.11.2026', '1', '82,3692', '82,3692']])];
        yield 'запись другой валюты' => ['<?xml version="1.0" encoding="windows-1251"?><ValCurs ID="R01235"><Record Date="01.12.2026" Id="R01239"><Nominal>1</Nominal><Value>96,1000</Value><VunitRate>96,1</VunitRate></Record></ValCurs>'];
        yield 'несуществующая дата' => [CbrXml::valCurs('R01235', [['31.02.2026', '1', '82,3692', '82,3692']])];
        // Колонка курса — numeric(18,8): такой курс оборвал бы запись всех валют либо округлился молча.
        yield 'курс не помещается в колонку' => [CbrXml::valCurs('R01235', [['01.12.2026', '1', '10000000000', '10000000000']])];
        yield 'курс точнее восьми знаков' => [CbrXml::valCurs('R01235', [['01.12.2026', '1', '82,3692', '82,369200001']])];
        yield 'два разных курса на одну дату' => [CbrXml::valCurs('R01235', [['01.12.2026', '1', '82,3692', '82,3692'], ['01.12.2026', '1', '82,4000', '82,4']])];
    }

    private function client(MockHttpClient $http): CbrRateClient
    {
        return new CbrRateClient($http, new NullLogger(), self::URL);
    }
}
