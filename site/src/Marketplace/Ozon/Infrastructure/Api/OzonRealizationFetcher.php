<?php

declare(strict_types=1);

namespace App\Marketplace\Ozon\Infrastructure\Api;

use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Exception\MarketplaceApiException;
use App\Marketplace\Exception\MarketplaceAuthException;
use App\Marketplace\Exception\MarketplaceBadRequestException;
use App\Marketplace\Exception\MarketplaceInvalidApiResponseException;
use App\Marketplace\Exception\MarketplaceRateLimitException;
use App\Marketplace\Exception\MarketplaceTemporaryApiException;
use App\Marketplace\Infrastructure\Security\ConnectionApiKeyCodec;
use App\Shared\Infrastructure\Performance\PerformanceProbe;
use App\Shared\Infrastructure\Performance\PerformanceRecorder;
use App\Shared\Infrastructure\Performance\PerformanceStage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Загружает отчёт о реализации товаров Ozon за месяц.
 *
 * Номер отчёта (`/v1/report/finance/realization/list`) → заказ (`…/number/create`) → `/v1/report/info` → CSV.
 * Прежний `/v2/finance/realization` за ноябрь 2026 отдаёт пустые строки при готовом отчёте, отключение — 17.01.2027.
 * Результат — в форме прежнего метода: `result.header` + `result.rows`.
 *
 * @phpstan-import-type RealizationRow from OzonRealizationCsvParser
 */
final class OzonRealizationFetcher
{
    private const BASE_URL = 'https://api-seller.ozon.ru';
    private const ENDPOINT_LIST = '/v1/report/finance/realization/list';
    private const ENDPOINT_CREATE = '/v1/report/finance/realization/number/create';
    private const ENDPOINT_INFO = '/v1/report/info';
    private const ERROR_EXCERPT_LIMIT = 300;
    private const POLL_INTERVAL_SECONDS = 5;
    /** Вся цепочка — до 270 с: укладывается в блокировку пары (SyncOzonRealizationHandler::LOCK_TTL_SECONDS). */
    private const POLL_DEADLINE_SECONDS = 120;
    private const REQUEST_MAX_SECONDS = 30;
    private const DOWNLOAD_MAX_SECONDS = 60;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly HttpClientInterface $reportFileClient,
        private readonly LoggerInterface $logger,
        private readonly ConnectionApiKeyCodec $connectionApiKeyCodec,
        private readonly ClockInterface $clock,
        private readonly PerformanceRecorder $performance = new PerformanceRecorder(),
    ) {
    }

    /**
     * @return array{result: array{header: array{start_date: string, stop_date: string, number?: string}, rows: list<RealizationRow>}} пустые rows — отчёта за месяц ещё нет
     *
     * @throws MarketplaceApiException если API вернул ошибку (лимит, сбой Ozon, ключ, «не готово», неизвестный формат); сетевой сбой — TransportExceptionInterface
     */
    public function fetch(MarketplaceConnection $connection, int $year, int $month): array
    {
        $this->validatePeriod($year, $month);

        $this->logger->info('Ozon realization fetch started', [
            'year' => $year,
            'month' => $month,
        ]);

        // Время включает ожидание отчёта и разбор CSV.
        $data = $this->performance->measure(PerformanceStage::ApiFetch, function (PerformanceProbe $probe) use ($connection, $year, $month): array {
            $from = sprintf('%04d-%02d-01', $year, $month);
            $to = (new \DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');
            $header = ['start_date' => $from, 'stop_date' => $to];

            $number = $this->reportNumber($connection, $from, $to);
            if (null === $number) {
                return ['result' => ['header' => $header, 'rows' => []]];
            }

            $code = $this->post($connection, self::ENDPOINT_CREATE, ['number' => $number], $from, $to)['code'] ?? null;
            if (!is_string($code) || '' === $code) {
                throw new MarketplaceInvalidApiResponseException('Ozon realization report has no code.', 200, '', $from, $to);
            }

            $csv = $this->download($this->awaitFile($connection, $code, $from, $to), $from, $to);
            $rows = OzonRealizationCsvParser::parse($csv);
            $probe->rows(count($rows))->bytes(strlen($csv));

            return ['result' => ['header' => $header + ['number' => $number], 'rows' => $rows]];
        });

        $this->logger->info('Ozon realization fetched', [
            'year' => $year,
            'month' => $month,
            'rows_count' => count($data['result']['rows']),
        ]);

        return $data;
    }

    /**
     * Номер единственного отчёта за весь месяц; null — отчёта ещё нет. Несколько отчётов или часть месяца —
     * ошибка: как их складывать, Ozon не описал, а неполный месяц нельзя записать в учёт как полный.
     */
    private function reportNumber(MarketplaceConnection $connection, string $from, string $to): ?string
    {
        $reports = $this->post($connection, self::ENDPOINT_LIST, ['from' => $from, 'to' => $to], $from, $to)['reports'] ?? [];
        if ([] === $reports) {
            return null;
        }

        $report = is_array($reports) && 1 === count($reports) ? reset($reports) : null;
        $number = is_array($report) ? ($report['number'] ?? null) : null;
        if (!is_array($report) || !is_scalar($number) || '' === (string) $number
            || $from !== $this->reportDate($report['from'] ?? null) || $to !== $this->reportDate($report['to'] ?? null)) {
            throw new MarketplaceInvalidApiResponseException(sprintf('Ozon returned something other than one full-month realization report for %s..%s.', $from, $to), 200, mb_substr(json_encode($reports) ?: '', 0, self::ERROR_EXCERPT_LIMIT), $from, $to);
        }

        return (string) $number;
    }

    /** Ozon отдаёт день без ведущего нуля: `2026-11-1`. */
    private function reportDate(mixed $value): ?string
    {
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-n-j', $value) : false;

        return false === $date ? null : $date->format('Y-m-d');
    }

    private function awaitFile(MarketplaceConnection $connection, string $code, string $from, string $to): string
    {
        $deadline = $this->clock->now()->modify(sprintf('+%d seconds', self::POLL_DEADLINE_SECONDS));
        while ($this->clock->now() < $deadline) {
            $this->clock->sleep(self::POLL_INTERVAL_SECONDS);
            $report = $this->post($connection, self::ENDPOINT_INFO, ['code' => $code], $from, $to)['result'] ?? null;
            $status = is_array($report) ? ($report['status'] ?? null) : null;

            if ('failed' === $status) {
                throw new MarketplaceTemporaryApiException('Ozon failed to build the realization report.', 200, '', $from, $to);
            }
            if ('success' === $status) {
                $file = $report['file'] ?? null;
                if (!is_string($file) || !str_starts_with($file, 'https://')) {
                    throw new MarketplaceInvalidApiResponseException('Ozon realization report has no https file link.', 200, '', $from, $to);
                }

                return $file;
            }
        }

        throw new MarketplaceTemporaryApiException('Ozon realization report was not built in time.', 200, '', $from, $to);
    }

    /** Ссылка подписана: ключи кабинета не отправляются, сама ссылка не попадает ни в ошибку, ни в журнал (клиент без логгера). */
    private function download(string $file, string $from, string $to): string
    {
        try {
            $response = $this->reportFileClient->request('GET', $file, ['max_duration' => self::DOWNLOAD_MAX_SECONDS]);
            $status = $response->getStatusCode();
            $csv = 200 === $status ? $response->getContent() : null;
        } catch (TransportExceptionInterface) {
            throw new MarketplaceTemporaryApiException('Ozon realization report download failed.', 0, '', $from, $to);
        }

        return $csv ?? throw new MarketplaceTemporaryApiException('Ozon realization report file is not available.', $status, '', $from, $to);
    }

    /**
     * @param array<string, string> $body
     *
     * @return array<array-key, mixed>
     */
    private function post(MarketplaceConnection $connection, string $endpoint, array $body, string $from, string $to): array
    {
        $response = $this->httpClient->request('POST', self::BASE_URL.$endpoint, [
            'headers' => $this->buildHeaders($connection),
            'json' => $body,
            'max_duration' => self::REQUEST_MAX_SECONDS,
        ]);

        if (200 !== $response->getStatusCode()) {
            throw $this->apiFailure($response->getStatusCode(), $response, $from, $to);
        }

        return $response->toArray();
    }

    /**
     * Статус ответа → тип исключения, чтобы вызывающий отличал лимит, сбой Ozon, ключ и «отчёт ещё не готов».
     * В исключение уезжает короткий фрагмент ответа неуспешного запроса (не данные продавца).
     */
    private function apiFailure(int $status, ResponseInterface $response, string $from, string $to): MarketplaceApiException
    {
        $excerpt = mb_substr($response->getContent(false), 0, self::ERROR_EXCERPT_LIMIT);

        return match (true) {
            429 === $status => new MarketplaceRateLimitException($status, $excerpt, $from, $to, $this->retryAfterSeconds($response)),
            401 === $status, 403 === $status => new MarketplaceAuthException('Ozon realization API rejected the API key.', $status, $excerpt, $from, $to),
            $status >= 500 => new MarketplaceTemporaryApiException('Ozon realization API is temporarily unavailable.', $status, $excerpt, $from, $to),
            default => new MarketplaceBadRequestException(sprintf('Ozon realization API returned HTTP %d for %s..%s', $status, $from, $to), $status, $excerpt, $from, $to),
        };
    }

    private function retryAfterSeconds(ResponseInterface $response): ?int
    {
        try {
            $value = $response->getHeaders(false)['retry-after'][0] ?? null;
        } catch (\Throwable) {
            return null;
        }

        return is_string($value) && ctype_digit(trim($value)) ? (int) trim($value) : null;
    }

    /**
     * Проверяем что запрашиваем не будущий месяц и не слишком старый.
     */
    private function validatePeriod(int $year, int $month): void
    {
        if ($month < 1 || $month > 12) {
            throw new \InvalidArgumentException(sprintf('Invalid month: %d', $month));
        }

        $now = new \DateTimeImmutable();
        $requestedPeriod = new \DateTimeImmutable(sprintf('%d-%02d-01', $year, $month));

        // Нельзя запросить текущий или будущий месяц — отчёт ещё не сформирован
        if ($requestedPeriod >= $now->modify('first day of this month')) {
            throw new \InvalidArgumentException(sprintf('Cannot fetch realization for current or future month: %d-%02d. Report is available after 5th of the following month.', $year, $month));
        }
    }

    /** @return array<string, string|null> */
    private function buildHeaders(MarketplaceConnection $connection): array
    {
        return [
            'Client-Id' => $connection->getClientId(),
            'Api-Key' => $this->connectionApiKeyCodec->apiKeyFor($connection),
            'Content-Type' => 'application/json',
        ];
    }
}
