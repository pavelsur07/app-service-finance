<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Application\Service;

use App\MarketplaceOzon\Domain\OzonAccrualTypeSeed;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;

final readonly class OzonAccrualTypeDictionary
{
    public const RESOURCE = 'ozon.finance.accrual-types';

    public function __construct(private MarketplaceRawFactsFacadeInterface $sourceFacts)
    {
    }

    /** @return array<string, string> Названия по коду операции, справочник Ozon поверх встроенных названий. */
    public function names(): array
    {
        $names = [];
        foreach (OzonAccrualTypeSeed::TYPES as $typeId => [$name]) {
            $names['ozon:service:'.$typeId] = $name;
        }

        foreach ($this->sourceFacts->latestReferenceFacts(self::RESOURCE) as $fact) {
            if (1 !== preg_match('/^ozon:accrual-types:([1-9][0-9]*)$/D', $fact->sourceKey, $matches)) {
                continue;
            }

            $sourceType = 'ozon:service:'.$matches[1];
            $name = $fact->payload['name'] ?? null;
            $description = $fact->payload['description'] ?? null;
            $label = is_string($description) ? trim($description) : '';
            if ('' === $label && !isset($names[$sourceType]) && is_string($name)) {
                $label = trim($name);
            }
            if ('' !== $label) {
                $names[$sourceType] = $label;
            }
        }

        return $names;
    }
}
