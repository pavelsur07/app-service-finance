<?php

declare(strict_types=1);

namespace App\MoySklad\Application;

use App\MoySklad\Application\DTO\ParsedPage;
use App\MoySklad\Domain\StockAssortmentSnapshot;
use App\MoySklad\Domain\StockCostSnapshot;
use App\MoySklad\Domain\StockLevelSnapshot;
use App\MoySklad\Exception\StockSyncException;
use Ramsey\Uuid\Uuid;

final class StockReportPageParser
{
    /** @return ParsedPage<StockAssortmentSnapshot> */
    public function parse(string $json): ParsedPage
    {
        $decimalMarker = '__moysklad_decimal_'.bin2hex(random_bytes(16));
        try {
            $page = json_decode($this->preserveMetricLexemes($json, $decimalMarker, ['"stock"', '"reserve"', '"inTransit"']), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new StockSyncException('invalid_response');
        }
        if (!is_array($page) || array_is_list($page)) {
            throw new StockSyncException('invalid_response');
        }
        $meta = $page['meta'] ?? null;
        $rows = $page['rows'] ?? null;
        $size = is_array($meta) ? ($meta['size'] ?? null) : null;
        $limit = is_array($meta) ? ($meta['limit'] ?? null) : null;
        $offset = is_array($meta) ? ($meta['offset'] ?? null) : null;
        if (!is_array($meta) || 'stockbystore' !== ($meta['type'] ?? null) || !is_array($rows) || !array_is_list($rows)
            || !is_int($size) || $size < 0 || !is_int($limit) || $limit < 1 || $limit > 1000
            || !is_int($offset) || $offset < 0 || $offset > $size
            || count($rows) !== max(0, min($limit, $size - $offset))) {
            throw new StockSyncException('invalid_response');
        }

        $snapshots = [];
        $seenAssortment = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new StockSyncException('invalid_response');
            }
            [$type, $externalId] = $this->identity($row['meta'] ?? null, ['product', 'variant']);
            $assortmentKey = $type.':'.$externalId;
            if (isset($seenAssortment[$assortmentKey])) {
                throw new StockSyncException('invalid_response');
            }
            $seenAssortment[$assortmentKey] = true;

            $rawLevels = $row['stockByStore'] ?? null;
            if (!is_array($rawLevels) || !array_is_list($rawLevels)) {
                throw new StockSyncException('invalid_response');
            }
            $levels = [];
            $seenStores = [];
            foreach ($rawLevels as $rawLevel) {
                if (!is_array($rawLevel)) {
                    throw new StockSyncException('invalid_response');
                }
                [, $storeExternalId] = $this->identity($rawLevel['meta'] ?? null, ['store']);
                if (isset($seenStores[$storeExternalId]) || !is_string($rawLevel['name'] ?? null) || '' === trim($rawLevel['name']) || mb_strlen(trim($rawLevel['name'])) > 255) {
                    throw new StockSyncException('invalid_response');
                }
                $seenStores[$storeExternalId] = true;
                $levels[] = new StockLevelSnapshot(
                    $storeExternalId,
                    $this->decimal($rawLevel['stock'] ?? null, $decimalMarker),
                    $this->decimal($rawLevel['reserve'] ?? null, $decimalMarker),
                    $this->decimal($rawLevel['inTransit'] ?? null, $decimalMarker),
                );
            }
            $snapshots[] = new StockAssortmentSnapshot($type, $externalId, $levels);
        }

        return new ParsedPage($size, $limit, $offset, $snapshots);
    }

    /**
     * Отчёт `report/stock/all`: только себестоимость единицы. Нет `price` — у токена нет права видеть себестоимость.
     *
     * @return ParsedPage<StockCostSnapshot>
     */
    public function parseCosts(string $json): ParsedPage
    {
        $decimalMarker = '__moysklad_decimal_'.bin2hex(random_bytes(16));
        try {
            $page = json_decode($this->preserveMetricLexemes($json, $decimalMarker, ['"price"']), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new StockSyncException('invalid_response');
        }
        $meta = is_array($page) ? ($page['meta'] ?? null) : null;
        $rows = is_array($page) ? ($page['rows'] ?? null) : null;
        $size = is_array($meta) ? ($meta['size'] ?? null) : null;
        $limit = is_array($meta) ? ($meta['limit'] ?? null) : null;
        $offset = is_array($meta) ? ($meta['offset'] ?? null) : null;
        if (!is_array($rows) || !array_is_list($rows) || !is_int($size) || $size < 0 || !is_int($limit) || $limit < 1 || $limit > 1000
            || !is_int($offset) || $offset < 0 || $offset > $size || count($rows) !== max(0, min($limit, $size - $offset))) {
            throw new StockSyncException('invalid_response', detail: sprintf('page_meta s=%s l=%s o=%s r=%s', self::metaValue($size), self::metaValue($limit), self::metaValue($offset), is_array($rows) ? count($rows) : get_debug_type($rows)));
        }
        $costs = [];
        foreach ($rows as $row) {
            $type = is_array($row) && is_array($row['meta'] ?? null) ? ($row['meta']['type'] ?? null) : null;
            if (!in_array($type, ['product', 'variant'], true)) {
                continue; // услуги и комплекты в снимок остатков не попадают
            }
            try {
                [$type, $externalId] = $this->identity($row['meta'], ['product', 'variant']);
            } catch (StockSyncException) {
                throw new StockSyncException('invalid_response', detail: 'row_identity');
            }
            if (!array_key_exists('price', $row)) {
                throw new StockSyncException('forbidden');
            }
            if (null === $row['price']) {
                continue; // себестоимость не определена — позиция без цены, склад оценивается неполно
            }
            try {
                $price = $this->decimal($row['price'], $decimalMarker, true); // себестоимость = сумма / количество: float с длинной дробью
            } catch (StockSyncException) {
                throw new StockSyncException('invalid_response', detail: 'price_format');
            }
            if (str_starts_with($price, '-')) {
                continue; // отрицательная себестоимость (отрицательные остатки) — позиция без цены, а не сбой всего отчёта
            }
            $costs[] = new StockCostSnapshot($type, $externalId, $price);
        }

        return new ParsedPage($size, $limit, $offset, $costs);
    }

    /** @param list<string> $allowedTypes
     * @return array{string, string}
     */
    private function identity(mixed $meta, array $allowedTypes): array
    {
        $type = is_array($meta) ? ($meta['type'] ?? null) : null;
        $href = is_array($meta) ? ($meta['href'] ?? null) : null;
        if (!is_string($type) || !in_array($type, $allowedTypes, true) || !is_string($href)
            || 1 !== preg_match('~^https://api\.moysklad\.ru/api/remap/1\.2/entity/([a-z]+)/([0-9a-fA-F-]{36})(?:\?[^#]*)?$~D', $href, $match)
            || $match[1] !== $type || !Uuid::isValid($match[2])) {
            throw new StockSyncException('invalid_response');
        }

        return [$type, strtolower($match[2])];
    }

    private function decimal(mixed $value, string $marker, bool $round = false): string
    {
        if (!is_array($value) || [$marker] !== array_keys($value)
            || !is_string($value[$marker])) {
            throw new StockSyncException('invalid_response');
        }

        return $this->normalizeDecimalLexeme($value[$marker], $round);
    }

    private static function metaValue(mixed $value): string
    {
        return is_int($value) ? (string) $value : get_debug_type($value);
    }

    /** @param bool $round больше 10 знаков дроби — округлить половину от нуля, иначе отказ */
    private function normalizeDecimalLexeme(string $lexeme, bool $round = false): string
    {
        if (1 !== preg_match('/^(?<sign>-?)(?<integer>0|[1-9]\d*)(?:\.(?<fraction>\d+))?(?:[eE](?<exponent>[+-]?\d+))?$/D', $lexeme, $match)) {
            throw new StockSyncException('invalid_response');
        }

        $fraction = $match['fraction'] ?? '';
        $digits = ltrim($match['integer'].$fraction, '0');
        if ('' === $digits) {
            return '0';
        }

        $rawExponent = $match['exponent'] ?? '0';
        $exponentMagnitude = ltrim(ltrim($rawExponent, '+-'), '0');
        if (strlen($exponentMagnitude) > 2) {
            throw new StockSyncException('invalid_response');
        }
        $scale = strlen($fraction) - (int) $rawExponent;
        while ($scale > 0 && str_ends_with($digits, '0')) {
            $digits = substr($digits, 0, -1);
            --$scale;
        }

        if ($scale <= 0) {
            $integerLength = strlen($digits) - $scale;
            if ($integerLength > 20) {
                throw new StockSyncException('invalid_response');
            }
            $normalized = $digits.str_repeat('0', -$scale);
        } else {
            $integerLength = max(0, strlen($digits) - $scale);
            if ($integerLength > 20 || ($scale > 10 && !$round)) {
                throw new StockSyncException('invalid_response');
            }
            if (0 === $integerLength) {
                $normalized = '0.'.str_repeat('0', $scale - strlen($digits)).$digits;
            } else {
                $normalized = substr($digits, 0, $integerLength).'.'.substr($digits, $integerLength);
            }
        }

        $normalized = '-' === $match['sign'] ? '-'.$normalized : $normalized;
        if ($scale > 10) {
            $normalized = str_starts_with($normalized, '-') ? bcsub($normalized, '0.00000000005', 10) : bcadd($normalized, '0.00000000005', 10);
            $normalized = rtrim(rtrim($normalized, '0'), '.');
            $normalized = '-0' === $normalized ? '0' : $normalized;
        }

        return $normalized;
    }

    /** @param list<string> $tokens */
    private function preserveMetricLexemes(string $json, string $marker, array $tokens): string
    {
        $result = '';
        $length = strlen($json);
        for ($offset = 0; $offset < $length;) {
            if ('"' !== $json[$offset]) {
                $result .= $json[$offset++];

                continue;
            }

            $start = $offset++;
            while ($offset < $length) {
                if ('\\' === $json[$offset]) {
                    $offset += 2;

                    continue;
                }
                if ('"' === $json[$offset++]) {
                    break;
                }
            }
            $token = substr($json, $start, $offset - $start);
            $result .= $token;
            if (!in_array($token, $tokens, true)) {
                continue;
            }

            $cursor = $offset;
            while ($cursor < $length && str_contains(" \t\r\n", $json[$cursor])) {
                ++$cursor;
            }
            if ($cursor >= $length || ':' !== $json[$cursor]) {
                continue;
            }
            ++$cursor;
            while ($cursor < $length && str_contains(" \t\r\n", $json[$cursor])) {
                ++$cursor;
            }
            if (1 !== preg_match('/\G-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?/', $json, $match, 0, $cursor)) {
                continue;
            }

            $result .= substr($json, $offset, $cursor - $offset);
            $result .= '{"'.$marker.'":"'.$match[0].'"}';
            $offset = $cursor + strlen($match[0]);
        }

        return $result;
    }
}
