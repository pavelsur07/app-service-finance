<?php

declare(strict_types=1);

namespace App\Company\Command;

use App\Company\Application\LinkAccountsAction;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:company:link-accounts', description: 'Привязать прежние компании к аккаунтам их владельцев')]
final class LinkAccountsCommand extends Command
{
    public function __construct(private readonly LinkAccountsAction $link)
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
        $count = $this->link->report()['missing'];
        $output->writeln('Без аккаунта: '.$count);
        if (!$input->getOption('execute')) {
            return self::SUCCESS;
        }
        if ((string) $count !== $input->getOption('expected-count')) {
            $output->writeln('<error>Проверьте --expected-count по свежему отчёту.</error>');

            return self::INVALID;
        }

        $changed = ($this->link)($count);
        $remaining = $this->link->report()['missing'];
        $output->writeln(sprintf('Привязано: %d. Осталось: %d.', $changed, $remaining));

        return 0 === $remaining && $count === $changed ? self::SUCCESS : self::FAILURE;
    }
}
