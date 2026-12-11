<?php

declare(strict_types=1);

namespace App\Billing\Application;

use App\Billing\Enum\TariffFeature;
use App\Billing\Repository\TariffRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Настройки тарифов: какие функции входят в каждый действующий тариф. Точка входа, коммитит сама.
 */
final class SaveTariffFeaturesAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TariffRepository $tariffs,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, list<TariffFeature>> $featuresByTariff по коду тарифа; тарифа нет в списке — функций нет
     */
    public function __invoke(array $featuresByTariff): void
    {
        $saved = [];
        foreach ($this->tariffs->findActiveOrdered() as $tariff) {
            $code = $tariff->getCode()->value;
            $tariff->changeFeatures($featuresByTariff[$code] ?? []);
            $saved[$code] = array_map(static fn (TariffFeature $f): string => $f->value, $featuresByTariff[$code] ?? []);
        }
        $this->entityManager->flush();

        $this->logger->info('Billing: функции тарифов изменены администратором', ['features' => $saved]);
    }
}
