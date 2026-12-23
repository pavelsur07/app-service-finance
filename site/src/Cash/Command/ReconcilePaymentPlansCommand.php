<?php

declare(strict_types=1);

namespace App\Cash\Command;

use App\Cash\Application\PaymentPlan\ReconcilePaymentPlansAction;
use App\Cash\Application\PaymentPlan\ReconciliationPeriod;
use App\Cash\Infrastructure\Query\CashIntegrityCompaniesQuery;
use App\Cash\Infrastructure\Query\PaymentPlanReconciliationQuery;
use App\Cash\Message\ReconcilePaymentPlansMessage;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'app:cash:reconcile-payment-plans', description: 'Сверка календаря с ДДС. Без --execute только просмотр.')]
final class ReconcilePaymentPlansCommand extends Command
{
    public function __construct(
        private readonly PaymentPlanReconciliationQuery $query,
        private readonly ReconcilePaymentPlansAction $action,
        private readonly CashIntegrityCompaniesQuery $companies,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('company-id', null, InputOption::VALUE_REQUIRED, 'UUID компании')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Первый день планов')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Последний день планов')
            ->addOption('nightly', null, InputOption::VALUE_NONE, 'Поставить в очередь последние 90 дней по компаниям с открытыми планами')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Только подсчёт')
            ->addOption('execute', null, InputOption::VALUE_NONE, 'Применить только точные совпадения');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $execute = (bool) $input->getOption('execute');
        $nightly = (bool) $input->getOption('nightly');
        $company = (string) $input->getOption('company-id');
        $today = new \DateTimeImmutable('today');
        if (($execute && $input->getOption('dry-run')) || (!$nightly && !Uuid::isValid($company))
            || ($nightly && (!$execute || '' !== $company || null !== $input->getOption('from') || null !== $input->getOption('to')))) {
            $output->writeln('<error>Выберите --company-id с периодом либо --nightly --execute. Режимы --dry-run и --execute несовместимы.</error>');

            return Command::INVALID;
        }
        if ($nightly) {
            $from = $today->modify('-89 days')->format('Y-m-d');
            $to = $today->format('Y-m-d');
            $companies = $this->companies->withOpenPlans($from, $to);
            foreach ($companies as $id) {
                $this->bus->dispatch(new ReconcilePaymentPlansMessage($id, $from, $to));
            }
            $this->logger->info('Nightly cash reconciliation queued', ['companies' => count($companies), 'from' => $from, 'to' => $to]);

            return Command::SUCCESS;
        }
        try {
            $period = new ReconciliationPeriod((string) $input->getOption('from'), (string) $input->getOption('to'));
        } catch (\DomainException $error) {
            $output->writeln($error->getMessage());

            return Command::INVALID;
        }
        $rows = $this->query->preview($company, $period->from, $period->to);
        $counts = array_count_values(array_column($rows, 'kind'));
        $matched = $execute ? $this->action->automatic($company, $period->from, $period->to) : 0;
        $output->writeln(sprintf('exact=%d probable=%d ambiguous_pairs=%d missing=%d matched=%d',
            $counts['exact'] ?? 0, $counts['probable'] ?? 0, $counts['ambiguous'] ?? 0, $counts['missing'] ?? 0, $matched));

        return Command::SUCCESS;
    }
}
