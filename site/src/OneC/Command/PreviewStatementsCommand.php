<?php

declare(strict_types=1);

namespace App\OneC\Command;

use App\OneC\Message\ImportPackage;
use App\OneC\MessageHandler\ImportPackageHandler;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:onec:preview-statements', description: 'Пробное сопоставление выписки без изменения операций')]
final class PreviewStatementsCommand extends Command
{
    public function __construct(private readonly ImportPackageHandler $handler)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        foreach (['company', 'connection', 'package'] as $name) {
            $this->addArgument($name, InputArgument::REQUIRED);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $company = (string) $input->getArgument('company');
        $connection = (string) $input->getArgument('connection');
        $package = (string) $input->getArgument('package');
        if (!Uuid::isValid($company) || !Uuid::isValid($connection) || !Uuid::isValid($package)) {
            return self::INVALID;
        }
        $report = $this->handler->preview(new ImportPackage($company, $connection, $package));
        if ([] === $report || isset($report['error'])) {
            $output->writeln($report['code'] ?? 'statement_unavailable');

            return self::FAILURE;
        }
        $report['balance_mismatches'] = \count(array_filter($report['reconciliation'], static fn (array $row): bool => '0.00' !== $row['opening_delta'] || '0.00' !== $row['closing_delta']));
        unset($report['reconciliation'], $report['scopes']);
        $output->writeln(json_encode($report, \JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
