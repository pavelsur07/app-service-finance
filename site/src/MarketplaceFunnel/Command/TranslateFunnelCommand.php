<?php

declare(strict_types=1);

namespace App\MarketplaceFunnel\Command;

use App\MarketplaceFunnel\Domain\FunnelRow;
use App\MarketplaceFunnel\Domain\OzonFunnelTranslator;
use App\MarketplaceFunnel\Domain\WbFunnelTranslator;
use App\MarketplaceFunnel\Domain\WbSearchTranslator;
use App\MarketplaceFunnel\Infrastructure\Query\FunnelStore;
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
 * Перевод фактов воронки Ozon и WB и поиска WB в таблицу `mfn_row` (cron каждые 15 минут, после `app:source-facts:pull`).
 *
 * День переводится, если у его фактов новая ревизия или сменилась версия правил. День — одна транзакция
 * и замена целиком; запись другой формы — день не переводится (в конце один `error`), остальные идут.
 */
#[AsCommand(name: 'app:marketplace-funnel:translate', description: 'Translates Ozon and WB funnel facts into the daily funnel table')]
final class TranslateFunnelCommand extends Command
{
    use LockableTrait;

    /** ресурс фактов → [канал, источник переходов] */
    public const RESOURCES = [
        OzonFunnelTranslator::RESOURCE => [OzonFunnelTranslator::CHANNEL, FunnelStore::SOURCE_TOTAL],
        WbFunnelTranslator::RESOURCE => [WbFunnelTranslator::CHANNEL, FunnelStore::SOURCE_TOTAL],
        WbSearchTranslator::RESOURCE => [WbSearchTranslator::CHANNEL, WbSearchTranslator::SOURCE],
    ];

    public function __construct(
        private readonly MarketplaceRawFactsFacadeInterface $sourceFacts,
        private readonly FunnelStore $store,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Max days per resource per run', '500');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->lock()) {
            $output->writeln('marketplace-funnel translate: another run is in progress, skipping');

            return self::SUCCESS;
        }

        try {
            $states = $this->store->dayStates();
            $limit = max(1, (int) $input->getOption('limit'));
            $total = $done = $rows = 0;
            $failed = [];
            // Предел — на ресурс: дни одного маркетплейса, которые не переводятся, не задерживают другой.
            foreach (self::RESOURCES as $resource => [$channel, $source]) {
                $due = [];
                foreach ($this->sourceFacts->periods($resource) as $period) {
                    $state = $states[FunnelStore::dayKey($period->companyId, $channel, $period->connectionRef, $period->periodKey, $source)] ?? null;
                    if (null === $state || $state['revision'] !== $period->revision || FunnelRow::RULES_VERSION !== $state['rules']) {
                        $due[] = $period;
                    }
                }
                $total += \count($due);
                foreach (\array_slice($due, 0, $limit) as $period) {
                    try {
                        $rows += $this->connection->transactional(fn (): int => $this->translateDay($resource, $period));
                        ++$done;
                    } catch (\Throwable $e) {
                        $failed[] = ['companyId' => $period->companyId, 'resource' => $resource, 'date' => $period->periodKey, 'error' => mb_substr($e->getMessage(), 0, 200)];
                    }
                }
            }

            if ([] !== $failed) {
                $this->logger->error('Funnel translation: days failed.', ['count' => \count($failed), 'days' => \array_slice($failed, 0, 10)]);
            }
            $this->logger->info('Funnel translation finished.', ['due' => $total, 'translated' => $done, 'rows' => $rows, 'failed' => \count($failed)]);
            $output->writeln(sprintf('marketplace-funnel translate: %d due, %d translated (%d rows), %d failed', $total, $done, $rows, \count($failed)));

            return [] === $failed ? self::SUCCESS : self::FAILURE;
        } finally {
            $this->release();
        }
    }

    /**
     * Ревизия периода прочитана раньше фактов: если между ними пришла следующая, день запишется с новыми
     * данными под старой ревизией и следующий прогон переведёт его ещё раз — расхождение живёт до 15 минут.
     */
    private function translateDay(string $resource, SourcePeriod $period): int
    {
        $rows = [];
        $available = true;
        foreach ($this->sourceFacts->activeFacts($period->companyId, $period->connectionRef, $resource, $period->periodKey) as $fact) {
            if (\in_array($fact->sourceKey, [OzonFunnelTranslator::UNAVAILABLE_KEY, WbSearchTranslator::UNAVAILABLE_KEY], true)) {
                $available = false;
                continue;
            }
            $rows[] = match ($resource) {
                OzonFunnelTranslator::RESOURCE => OzonFunnelTranslator::translate($fact->payload),
                WbFunnelTranslator::RESOURCE => WbFunnelTranslator::translate($fact->payload),
                WbSearchTranslator::RESOURCE => WbSearchTranslator::translate($fact->payload),
                default => throw new \LogicException('no funnel translator for '.$resource),
            };
        }
        [$channel, $source] = self::RESOURCES[$resource];
        $this->store->replaceDay($period->companyId, $period->connectionRef, $channel, $source, $period->periodKey, $period->revision, $available, $rows);

        return \count($rows);
    }
}
