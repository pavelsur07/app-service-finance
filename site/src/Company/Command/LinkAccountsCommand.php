<?php

declare(strict_types=1);

namespace App\Company\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:company:link-accounts', description: 'Привязать прежние компании к аккаунтам их владельцев')]
final class LinkAccountsCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('execute', null, InputOption::VALUE_NONE, 'Выполнить привязку')
            ->addOption('expected-count', null, InputOption::VALUE_REQUIRED, 'Число компаний без аккаунта в отчёте');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $missing = 'SELECT COUNT(*) FROM companies WHERE account_id IS NULL';
        $count = (int) $this->db->fetchOne($missing);
        $output->writeln('Без аккаунта: '.$count);
        if (!$input->getOption('execute')) {
            return self::SUCCESS;
        }
        if ((string) $count !== $input->getOption('expected-count')) {
            $output->writeln('<error>Проверьте --expected-count по свежему отчёту.</error>');

            return self::INVALID;
        }

        $changed = 0;
        while ($changed < $count) {
            $batch = $this->db->transactional(function (Connection $db): int {
                $rows = $db->fetchAllKeyValue('SELECT id, user_id FROM companies WHERE account_id IS NULL ORDER BY id LIMIT 100 FOR UPDATE');
                if (!$rows) {
                    return 0;
                }
                $ids = array_keys($rows);
                $db->executeStatement('INSERT INTO owner_account(owner_id) SELECT DISTINCT user_id FROM companies WHERE id IN (?) ORDER BY user_id ON CONFLICT DO NOTHING', [$ids], [\Doctrine\DBAL\ArrayParameterType::STRING]);

                return (int) $db->executeStatement('UPDATE companies SET account_id=user_id WHERE id IN (?) AND account_id IS NULL', [$ids], [\Doctrine\DBAL\ArrayParameterType::STRING]);
            });
            if (0 === $batch) {
                break;
            }
            $changed += $batch;
        }
        $remaining = (int) $this->db->fetchOne($missing);
        $output->writeln(sprintf('Привязано: %d. Осталось: %d.', $changed, $remaining));

        return 0 === $remaining && $count === $changed ? self::SUCCESS : self::FAILURE;
    }
}
