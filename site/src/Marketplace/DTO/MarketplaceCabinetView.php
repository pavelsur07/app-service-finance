<?php

declare(strict_types=1);

namespace App\Marketplace\DTO;

use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Enum\MarketplaceConnectionState;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;

/**
 * Кабинет компании на маркетплейсе для страницы «Подключения».
 *
 * Unique `(company_id, marketplace, connection_type)` даёт не больше одного
 * Seller и одного Performance на маркетплейс, поэтому кабинет = маркетплейс.
 */
final readonly class MarketplaceCabinetView
{
    public function __construct(
        public MarketplaceType $marketplace,
        public ?MarketplaceConnection $seller,
        public ?MarketplaceConnection $performance,
    ) {
    }

    /**
     * Кабинеты в порядке первого появления маркетплейса в списке.
     *
     * @param iterable<MarketplaceConnection> $connections
     *
     * @return list<self>
     */
    public static function group(iterable $connections): array
    {
        $byMarketplace = [];
        foreach ($connections as $connection) {
            $byMarketplace[$connection->getMarketplace()->value][$connection->getConnectionType()->value] = $connection;
        }

        $cabinets = [];
        foreach ($byMarketplace as $marketplace => $pair) {
            $cabinets[] = new self(
                MarketplaceType::from($marketplace),
                $pair[MarketplaceConnectionType::SELLER->value] ?? null,
                $pair[MarketplaceConnectionType::PERFORMANCE->value] ?? null,
            );
        }

        return $cabinets;
    }

    /** Кабинет называется по Seller; название Performance — только у кабинета без Seller. */
    public function name(): ?string
    {
        return null !== $this->seller ? $this->seller->getName() : $this->performance?->getName();
    }

    /** Для Twig: статический `MarketplaceConnectionState::of()` из шаблона не вызвать. */
    public function stateOf(MarketplaceConnection $connection): MarketplaceConnectionState
    {
        return MarketplaceConnectionState::of($connection);
    }

    /** Performance API есть только у Ozon. */
    public function canAddPerformance(): bool
    {
        return MarketplaceType::OZON === $this->marketplace && null === $this->performance;
    }
}
