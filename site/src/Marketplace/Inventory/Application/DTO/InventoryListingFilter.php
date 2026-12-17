<?php

declare(strict_types=1);

namespace App\Marketplace\Inventory\Application\DTO;

final readonly class InventoryListingFilter
{
    /** @param array<string, string> $params */
    private function __construct(public array $params)
    {
    }

    /** @param array<string, mixed> $query */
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
}
