<?php

declare(strict_types=1);

namespace App\Cash\Command;

use App\Cash\Application\Service\CashSettlementSourceLifecycle;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Domain\Policy\CardPurchasePayeePolicy;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use App\Company\Facade\CompanyFacade;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Снимает банк-контрагента с оплат картой, загруженных до того, как импорт перестал его ставить.
 * Признак тот же, что в импорте, — CardPurchasePayeePolicy. Автоправила заполняют контрагента
 * только в пустом поле; снятие контрагента ставит их безопасное применение в очередь штатно —
 * CashTransactionAutoRulesListener, как правка операции в интерфейсе.
 *
 * Каждое снятие пишется в журнал изменений операции. Идемпотентна — повторный запуск берёт
 * только то, что осталось; порция фиксируется своей транзакцией. Замок периода —
 * как в app:cash:soft-delete-company-transactions: операция в закрытом периоде отклоняет
 * компанию целиком до любых изменений.
 */
#[AsCommand(
    name: 'app:cash:card-purchases:clear-bank-counterparty',
    description: 'Снимает банк-контрагента с оплат картой и запускает автоправила. Без --execute только считает.',
)]
final class ClearCardPurchaseBankCounterpartyCommand extends Command
{
    private const CHUNK = 100;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CompanyFacade $companyFacade,
        private readonly CashTransactionRepository $transactions,
        private readonly CardPurchasePayeePolicy $cardPurchasePayeePolicy,
        private readonly CashSettlementSourceLifecycle $settlementLifecycle,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('companyIds', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'UUID компаний')
            ->addOption('execute', null, InputOption::VALUE_NONE, 'Применить изменения; без флага команда только считает');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $execute = true === $input->getOption('execute');
        /** @var list<string> $companyIds */
        $companyIds = $input->getArgument('companyIds');
        $succeeded = true;
        foreach ($companyIds as $companyId) {
            $succeeded = $this->processCompany($io, $companyId, $execute) && $succeeded;
        }

        return $succeeded ? Command::SUCCESS : Command::FAILURE;
    }

    private function processCompany(SymfonyStyle $io, string $companyId, bool $execute): bool
    {
        $company = Uuid::isValid($companyId) ? $this->companyFacade->findById($companyId) : null;
        if (!$company instanceof Company) {
            $io->error(sprintf('Компания %s не найдена.', $companyId));

            return false;
        }
        $io->section($company->getName() ?? $companyId);

        $targets = $this->targets($companyId);
        if ([] === $targets) {
            $io->success('Снимать нечего.');

            return true;
        }

        $byBank = [];
        foreach ($targets as $target) {
            $byBank[$target['counterpartyName']] ??= ['count' => 0, 'total' => '0.00'];
            ++$byBank[$target['counterpartyName']]['count'];
            $byBank[$target['counterpartyName']]['total'] = bcadd($byBank[$target['counterpartyName']]['total'], $target['amount'], 2);
        }
        foreach ($byBank as $name => $summary) {
            $io->writeln(sprintf('%s: %d на %s', $name, $summary['count'], $summary['total']));
        }

        $lock = $company->getFinanceLockBefore();
        $lockedBefore = null !== $lock && [] !== array_filter($targets, static fn (array $target): bool => $target['occurredAt'] < $lock)
            ? $lock->format('Y-m-d')
            : null;

        if (!$execute) {
            $io->warning(sprintf('Read-only режим. Будет снят банк: %d. Повторите с --execute, чтобы применить.', count($targets)));
            if (null !== $lockedBefore) {
                $io->warning(sprintf('--execute будет отклонён: есть операции в закрытом периоде (раньше %s).', $lockedBefore));
            }

            return true;
        }
        if (null !== $lockedBefore) {
            $io->error(sprintf('Компания пропущена: есть операции в закрытом периоде (раньше %s).', $lockedBefore));

            return false;
        }

        $cleared = 0;
        try {
            foreach (array_chunk(array_column($targets, 'id'), self::CHUNK) as $ids) {
                $cleared += $this->entityManager->wrapInTransaction(fn (): int => $this->clearChunk($companyId, $ids));
                $this->entityManager->clear();
            }
        } finally {
            // Порции до сбоя уже зафиксированы — их изменение не теряем.
            $this->eventDispatcher->dispatch(new CashTransactionsChanged($companyId));
        }

        $left = count($this->targets($companyId));
        if ($left > 0) {
            $io->error(sprintf('Не завершено: осталось %d операций. Повторите команду.', $left));

            return false;
        }
        $io->success(sprintf('Банк снят: %d. Автоправила (безопасный режим) поставлены в очередь.', $cleared));

        return true;
    }

    /**
     * Оплаты картой, у которых контрагентом стоит банк; по возрастанию даты.
     *
     * @return list<array{id: string, occurredAt: \DateTimeImmutable, amount: string, description: ?string, counterpartyName: string}>
     */
    private function targets(string $companyId): array
    {
        return array_values(array_filter(
            $this->transactions->findActiveWithCounterparty($companyId),
            fn (array $row): bool => $this->cardPurchasePayeePolicy->isBankStandIn($row['description'], $row['counterpartyName']),
        ));
    }

    /**
     * @param list<string> $ids
     */
    private function clearChunk(string $companyId, array $ids): int
    {
        $company = $this->companyFacade->findById($companyId) ?? throw new \DomainException('Компания не найдена.');
        $this->settlementLifecycle->lockCompany($company);
        $lockBefore = $company->getFinanceLockBefore();
        sort($ids); // блокировки строк — по id, как в остальных массовых операциях
        $cleared = 0;
        foreach ($ids as $id) {
            // Блокировка строки до проверки: правка операции в интерфейсе и применение автоправил ждут.
            $transaction = $this->transactions->findOneByIdAndCompanyIdForUpdate($id, $companyId);
            $counterparty = $transaction?->getCounterparty();
            if (null === $transaction || null === $counterparty || $transaction->isDeleted()
                || !$this->cardPurchasePayeePolicy->isBankStandIn($transaction->getDescription(), $counterparty->getName())) {
                continue; // операцию успели изменить после отбора
            }
            if (null !== $lockBefore && $transaction->getOccurredAt() < $lockBefore) {
                throw new \DomainException('Транзакция в закрытом периоде.');
            }
            // ponytail: операция, уже учтённая во взаиморасчётах, здесь бросает исключение и останавливает
            // команду; порция откатывается. Такие операции разбирают вручную в интерфейсе.
            $this->settlementLifecycle->changing($transaction, true);
            // Журнал планируем до flush: запись слушателя из postUpdate в текущий UnitOfWork не попадает
            // (см. BulkDeleteCashTransactionsAction).
            $this->entityManager->persist(new AuditLog(
                $companyId,
                CashTransaction::class,
                $id,
                AuditLogAction::UPDATE,
                ['source' => 'cli:'.$this->getName(), 'changes' => ['counterparty' => ['before' => $counterparty->getId(), 'after' => null]]],
            ));
            $transaction->setCounterparty(null);
            ++$cleared;
        }

        return $cleared;
    }
}
