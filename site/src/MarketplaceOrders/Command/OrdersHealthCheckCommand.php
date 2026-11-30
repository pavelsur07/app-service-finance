<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Command;

use App\MarketplaceOrders\Infrastructure\Query\OrdersStore;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Гейт таблицы заказов (cron 09:44 МСК — после перевода 09:41 и до забора фактов 09:45):
 * - error: день с фактами не переведён на текущей ревизии или версии правил — переводчик стоит либо
 *   запись источника другой формы;
 * - error: строки `mord_line` дня расходятся с переведённым (число, Σ штук, Σ копеек) или строки без
 *   переведённого дня;
 * - error: статус отправления Ozon вне словаря переводчика — строка считается «заказана».
 *
 * exit 1 — штатный результат гейта.
 */
#[AsCommand(name: 'app:marketplace-orders:health-check', description: 'Orders table gate: untranslated days, rows differ from translated, unknown Ozon statuses')]
final class OrdersHealthCheckCommand extends Command
{
    public function __construct(
        private readonly MarketplaceRawFactsFacadeInterface $sourceFacts,
        private readonly OrdersStore $store,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $states = $this->store->dayStates();
        $behind = [];
        foreach (array_keys(TranslateOrdersCommand::RESOURCES) as $resource) {
            foreach (TranslateOrdersCommand::dueDays($this->sourceFacts, $states, $resource) as $period) {
                $behind[$period->companyId] = ($behind[$period->companyId] ?? 0) + 1;
            }
        }
        if ([] !== $behind) {
            $this->logger->error('Orders health: days are not translated.', ['count' => array_sum($behind), 'companyIds' => array_keys($behind)]);
        }
        $mismatch = $this->store->mismatchedDays();
        $orphans = $this->store->orphanLines();
        if ([] !== $mismatch || $orphans > 0) {
            $this->logger->error('Orders health: table rows differ from translated days.', ['count' => \count($mismatch), 'days' => \array_slice($mismatch, 0, 10), 'orphanLines' => $orphans]);
        }
        $unknown = $this->store->unknownStatuses();
        if ([] !== $unknown) {
            $this->logger->error('Orders health: Ozon posting statuses outside the dictionary.', ['statuses' => $unknown]);
        }

        $output->writeln(sprintf('marketplace-orders health: %d untranslated days, %d mismatched days, %d orphan lines, %d unknown statuses', array_sum($behind), \count($mismatch), $orphans, \count($unknown)));

        return [] === $behind && [] === $mismatch && 0 === $orphans && [] === $unknown ? self::SUCCESS : self::FAILURE;
    }
}
