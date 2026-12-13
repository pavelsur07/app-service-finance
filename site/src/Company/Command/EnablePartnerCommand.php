<?php

declare(strict_types=1);

namespace App\Company\Command;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:company:outsourcer', description: 'Администратор включает или приостанавливает кабинет партнёра')]
final class EnablePartnerCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('owner', InputArgument::REQUIRED, 'UUID владельца')
            ->addArgument('mode', InputArgument::REQUIRED, 'enable или suspend');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $input->getArgument('owner');
        $mode = $input->getArgument('mode');
        if (!\is_string($id) || !Uuid::isValid($id) || !\in_array($mode, ['enable', 'suspend'], true)) {
            return self::INVALID;
        }
        $changed = $this->db->executeStatement('UPDATE owner_account SET outsourcer=? WHERE owner_id=?', [(int) ('enable' === $mode), $id]);
        $output->writeln(1 === $changed ? 'Статус установлен.' : 'Аккаунт не найден.');

        return 1 === $changed ? self::SUCCESS : self::FAILURE;
    }
}
