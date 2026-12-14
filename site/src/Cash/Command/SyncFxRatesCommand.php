<?php

declare(strict_types=1);

namespace App\Cash\Command;

use App\Cash\Application\Fx\SyncFxRatesAction;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Курсы ЦБ РФ для отчёта ДДС в рублях (cron четыре раза в сутки). Блокировка не нужна:
 * три коротких запроса и идемпотентная запись.
 */
#[AsCommand(
    name: 'app:cash:fx-rates:sync',
    description: 'Loads official CBR exchange rates (USD, EUR, KZT) into fx_rate',
)]
final class SyncFxRatesCommand extends Command
{
    public function __construct(
        private readonly SyncFxRatesAction $sync,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ok = ($this->sync)($this->clock->now());
        $output->writeln($ok ? 'FX rates are up to date' : 'FX rates need attention: see the error log');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
