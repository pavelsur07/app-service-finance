<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Command;

use App\MarketplaceOrders\Domain\OrderLine;
use App\MarketplaceOrders\Domain\OzonOrderTranslator;
use App\MarketplaceOrders\Domain\WbSaleTranslator;
use App\MarketplaceOrders\Infrastructure\Query\OrdersStore;
use App\MarketplaceRawFacts\Application\DTO\SourcePeriod;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Перевод фактов заказов Ozon и отчёта о реализации WB в `mord_line` (cron каждые 15 минут, после
 * `app:source-facts:pull`).
 *
 * День переводится, если у его фактов новая ревизия или сменилась версия правил. День — одна транзакция
 * и замена целиком; запись другой формы — день не переводится (в конце один `error`), остальные идут.
 */
#[AsCommand(name: 'app:marketplace-orders:translate', description: 'Translates Ozon order and WB sale facts into order lines by order day')]
final class TranslateOrdersCommand extends Command
{
    use LockableTrait;

    /** ресурс фактов → [канал, источник] */
    public const array RESOURCES = [
        OzonOrderTranslator::RESOURCE_FBO => [OzonOrderTranslator::CHANNEL, 'fbo'],
        OzonOrderTranslator::RESOURCE_FBS => [OzonOrderTranslator::CHANNEL, 'fbs'],
        WbSaleTranslator::RESOURCE => [WbSaleTranslator::CHANNEL, 'sales'],
    ];

    public function __construct(
        private readonly MarketplaceRawFactsFacadeInterface $sourceFacts,
        private readonly OrdersStore $store,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    /**
     * Дни фактов ресурса, которых нет в `mord_day` на текущей ревизии и версии правил.
     *
     * @param array<string, array{revision: int, rules: string}> $states
     *
     * @return list<SourcePeriod>
     */
    public static function dueDays(MarketplaceRawFactsFacadeInterface $sourceFacts, array $states, string $resource, ?string $companyId = null): array
    {
        [$channel, $source] = self::RESOURCES[$resource];

        return array_values(array_filter(
            $sourceFacts->periods($resource, $companyId),
            static function (SourcePeriod $period) use ($states, $channel, $source): bool {
                $state = $states[OrdersStore::dayKey($period->companyId, $channel, $period->connectionRef, $source, $period->periodKey)] ?? null;

                return null === $state || $state['revision'] !== $period->revision || OrderLine::RULES_VERSION !== $state['rules'];
            },
        ));
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Max days per resource per run', '500');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->lock()) {
            $output->writeln('marketplace-orders translate: another run is in progress, skipping');

            return self::SUCCESS;
        }

        try {
            $states = $this->store->dayStates();
            $limit = max(1, (int) $input->getOption('limit'));
            $total = $done = $lines = 0;
            $failed = [];
            // Предел — на ресурс: дни одного ресурса, которые не переводятся, не задерживают другие.
            foreach (array_keys(self::RESOURCES) as $resource) {
                $due = self::dueDays($this->sourceFacts, $states, $resource);
                $total += \count($due);
                foreach (\array_slice($due, 0, $limit) as $period) {
                    try {
                        $lines += $this->connection->transactional(fn (): int => $this->translateDay($resource, $period));
                        ++$done;
                    } catch (\Throwable $e) {
                        $failed[] = ['companyId' => $period->companyId, 'resource' => $resource, 'date' => $period->periodKey, 'error' => mb_substr($e->getMessage(), 0, 200)];
                    }
                }
            }

            if ([] !== $failed) {
                $this->logger->error('Orders translation: days failed.', ['count' => \count($failed), 'days' => \array_slice($failed, 0, 10)]);
            }
            $this->logger->info('Orders translation finished.', ['due' => $total, 'translated' => $done, 'lines' => $lines, 'failed' => \count($failed)]);
            $output->writeln(sprintf('marketplace-orders translate: %d due, %d translated (%d lines), %d failed', $total, $done, $lines, \count($failed)));

            return [] === $failed ? self::SUCCESS : self::FAILURE;
        } finally {
            $this->release();
        }
    }

    /**
     * Ревизия периода прочитана раньше фактов: если между ними пришла следующая, день запишется с новыми
     * данными под старой ревизией и следующий прогон переведёт его ещё раз.
     */
    private function translateDay(string $resource, SourcePeriod $period): int
    {
        $lines = [];
        foreach ($this->sourceFacts->activeFacts($period->companyId, $period->connectionRef, $resource, $period->periodKey) as $fact) {
            if (WbSaleTranslator::RESOURCE === $resource) {
                $sale = WbSaleTranslator::translate($fact->sourceKey, $fact->payload);
                if (null !== $sale) {
                    $lines[] = $sale;
                }
                continue;
            }
            array_push($lines, ...OzonOrderTranslator::translate($fact->payload, $period->periodKey));
        }
        [$channel, $source] = self::RESOURCES[$resource];
        $this->store->replaceDay($period->companyId, $channel, $period->connectionRef, $source, $period->periodKey, $period->revision, $lines);

        return \count($lines);
    }
}
