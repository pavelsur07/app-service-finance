<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Cbr;

use App\Cash\Exception\CbrContractViolationException;
use App\Cash\Exception\CbrUnavailableException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Webmozart\Assert\Assert;

/**
 * Официальные курсы ЦБ РФ за период: `XML_dynamic.asp` (windows-1251, десятичная запятая).
 * В ответе только дни, на которые курс устанавливался: воскресений, понедельников и
 * праздников нет — в них действует предыдущий курс.
 *
 * Повторов внутри вызова нет: повтор — следующий запуск cron.
 */
final readonly class CbrRateClient
{
    /** Коды валют в справочнике ЦБ. Валюта без кода (криптовалюта) курса ЦБ не имеет. */
    public const CODES = ['USD' => 'R01235', 'EUR' => 'R01239', 'KZT' => 'R01335'];

    private const IDLE_TIMEOUT_SECONDS = 5.0;
    private const MAX_DURATION_SECONDS = 20.0;

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private string $url,
    ) {
    }

    /**
     * @return array<string, string> `Y-m-d` → рублей за единицу валюты, по возрастанию даты
     *
     * @throws CbrUnavailableException
     * @throws CbrContractViolationException
     */
    public function fetch(string $currency, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        Assert::keyExists(self::CODES, $currency);
        $code = self::CODES[$currency];
        $startedAt = microtime(true);
        $context = ['method' => 'GET', 'url' => $this->url, 'currency' => $currency, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];

        try {
            $response = $this->httpClient->request('GET', $this->url, [
                'query' => ['date_req1' => $from->format('d/m/Y'), 'date_req2' => $to->format('d/m/Y'), 'VAL_NM_RQ' => $code],
                'timeout' => self::IDLE_TIMEOUT_SECONDS,
                'max_duration' => self::MAX_DURATION_SECONDS,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            $this->logger->warning('CBR rates request failed.', $context + ['durationMs' => $this->elapsedMs($startedAt), 'exceptionClass' => $e::class]);

            throw CbrUnavailableException::transport($e);
        }

        $context += ['status' => $status, 'durationMs' => $this->elapsedMs($startedAt)];
        if (200 !== $status) {
            $this->logger->warning('CBR rates request failed.', $context);

            throw CbrUnavailableException::status($status);
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, options: \LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (false === $xml) {
            // Заглушка «технические работы» или пустое тело при 200 — тот же временный сбой, что и 503;
            // затянувшийся поймает проверка устаревания курсов.
            $this->logger->warning('CBR rates request failed.', $context + ['reason' => 'not_xml']);

            throw CbrUnavailableException::notXml();
        }

        $rates = $this->parse($xml, $code, $from->format('Y-m-d'), $to->format('Y-m-d'));
        $this->logger->info('CBR rates fetched.', $context + ['rates' => \count($rates)]);

        return $rates;
    }

    /**
     * Запись чужой валюты или с датой вне запрошенного диапазона — нарушение контракта: курс с датой
     * из будущего остановил бы догрузку (она идёт с последнего сохранённого дня) и скрыл устаревание.
     * Два разных курса на одну дату — тоже: какой из них верный, по ответу не определить.
     *
     * @return array<string, string>
     */
    private function parse(\SimpleXMLElement $xml, string $code, string $from, string $to): array
    {
        if ('ValCurs' !== $xml->getName() || $code !== (string) $xml['ID']) {
            throw CbrContractViolationException::at('ValCurs');
        }

        $rates = [];
        foreach ($xml->Record as $record) {
            $rawDate = (string) $record['Date'];
            $date = \DateTimeImmutable::createFromFormat('!d.m.Y', $rawDate);
            // Курс за единицу: у тенге `Value` — за 100 единиц (`Nominal`).
            $rate = str_replace(',', '.', (string) $record->VunitRate);
            $day = false === $date ? '' : $date->format('Y-m-d');
            if (false === $date || $date->format('d.m.Y') !== $rawDate || $day < $from || $day > $to
                || $code !== (string) $record['Id']
                // Границы колонки fx_rate.rate — numeric(18,8): длиннее — запись упала бы, точнее — округлилась бы молча.
                || 1 !== preg_match('/^\d{1,10}(\.\d{1,8})?$/', $rate) || 1 !== bccomp($rate, '0', 8)
                || (isset($rates[$day]) && 0 !== bccomp($rates[$day], $rate, 8))
            ) {
                throw CbrContractViolationException::at('Record');
            }
            $rates[$day] = $rate;
        }
        ksort($rates);

        return $rates;
    }

    private function elapsedMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
