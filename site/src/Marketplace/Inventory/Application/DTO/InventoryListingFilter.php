<?php

declare(strict_types=1);

namespace App\Marketplace\Inventory\Application\DTO;

final readonly class InventoryListingFilter
{
    /** @param array<string, string> $params */
    private function __construct(public array $params)
    {
    }

    /** @param array<array-key, mixed> $query */
    public static function fromQuery(array $query): self
    {
        $params = [];
        foreach (['marketplace', 'q', 'cost', 'product', 'barcode'] as $name) {
            $value = $query[$name] ?? null;
            if (!\is_string($value) || '' === ($value = trim($value))) {
                continue;
            }

            if (\in_array($name, ['marketplace', 'q'], true) || \in_array($value, ['set', 'missing'], true)) {
                $params[$name] = $value;
            }
        }

        return new self($params);
    }

    /** @return array<string, string> */
    public static function returnParams(string $referer): array
    {
        $query = parse_url($referer, \PHP_URL_QUERY);
        parse_str(\is_string($query) ? $query : '', $raw);
        $params = self::fromQuery($raw)->params;
        $page = $raw['page'] ?? null;
        if (!\is_string($page) || !ctype_digit($page)) {
            return $params;
        }

        // Сохраняем порядок параметров URL после сохранения себестоимости.
        $marketplace = array_intersect_key($params, ['marketplace' => true]);

        return $marketplace + ['page' => $page] + $params;
    }
}
