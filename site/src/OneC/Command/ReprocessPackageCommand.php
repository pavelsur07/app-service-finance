<?php

declare(strict_types=1);

namespace App\OneC\Command;

use App\OneC\Message\ImportPackage;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'app:onec:reprocess', description: 'Повторно разобрать полный пакет 1С')]
final class ReprocessPackageCommand extends Command
{
    public function __construct(private readonly Connection $db, private readonly MessageBusInterface $bus)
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
        $ready = $this->db->fetchOne(<<<'SQL'
            SELECT count(*) = max(p.parts_total) FROM onec_package p
            JOIN onec_connection c ON c.id = p.connection_id
            WHERE c.company_id = ? AND c.id = ? AND p.package_id = ? AND c.status = 'connected'
              AND p.kind = 'bank_statements' AND p.organization_guids IS NOT NULL
            SQL, [$company, $connection, $package]);
        if (!$ready) {
            $output->writeln('<error>Полный пакет не найден или подключение недоступно.</error>');

            return self::FAILURE;
        }
        $this->bus->dispatch(new ImportPackage($company, $connection, $package, true));
        $output->writeln('Пакет отправлен на повторный разбор.');

        return self::SUCCESS;
    }
}
