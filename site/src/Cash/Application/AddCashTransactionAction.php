<?php

declare(strict_types=1);

namespace App\Cash\Application;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\CashTransactionResponsibilityCenterResolver;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class AddCashTransactionAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Service\CashSettlementSourceLifecycle $settlementLifecycle,
        private readonly CashTransactionService $transactions,
        private readonly DailyBalanceRecalculator $recalculator,
        private readonly CashTransactionRepository $txRepo,
        private readonly PaymentPlanMatcher $paymentPlanMatcher,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly CashTransactionResponsibilityCenterResolver $responsibilityCenterResolver,
        private readonly CashTransactionSplitSynchronizer $splitSynchronizer,
        private readonly ManagerRegistry $managerRegistry,
    ) {
    }

    /** Создание внутри транзакции вызывающего; он же отправляет событие кэша после commit. */
    public function createInCurrentTransaction(CashTransactionDTO $dto): CashTransaction
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Caller-owned cash creation requires a transaction.');
        }
        if (null === $dto->idempotencyKey) {
            throw new \LogicException('Caller-owned cash creation requires a stable transaction ID.');
        }

        return $this->create($dto, true);
    }

    /**
     * Создание транзакции ДДС.
     * Важно: сперва пишем транзакцию (flush), затем — пересчитываем факты, чтобы расчёт шёл по актуальным данным;
     * всё это — одна транзакция БД, событие для кэша — после commit.
     *
     * @throws ORMException
     */
    public function __invoke(CashTransactionDTO $dto): CashTransaction
    {
        return $this->create($dto, false);
    }

    private function create(CashTransactionDTO $dto, bool $callerOwnsTransaction): CashTransaction
    {
        $company = $this->transactions->resolveCompany($dto->companyId);
        $account = $this->transactions->resolveAccount($dto->moneyAccountId, $dto->companyId);
        $currency = $this->transactions->resolveCurrencyForAccount($dto->currency, $account);
        $counterparty = $this->transactions->resolveCounterparty($dto->counterpartyId, $dto->companyId);
        $category = $this->transactions->resolveCategory($dto->cashflowCategoryId, $dto->companyId);

        // Повторная отправка формы создания: транзакция с ключом повтора уже есть — она и
        // результат. Гонку двух одновременных отправок останавливает PK (ключ = ID).
        if (null !== $dto->idempotencyKey) {
            $repeated = $this->txRepo->findOneByIdAndCompanyId($dto->idempotencyKey, $dto->companyId);
            if ($repeated instanceof CashTransaction) {
                // Транзакция и её остатки закоммичены одним действием; сброс кэша безопасно
                // повторить — первый запрос мог упасть сразу после commit.
                if (!$callerOwnsTransaction) {
                    $this->eventDispatcher->dispatch(new CashTransactionsChanged($dto->companyId));
                }

                return $repeated;
            }
        }

        $existingTransaction = null;
        if (null !== $dto->importSource && null !== $dto->externalId) {
            $existingTransaction = $this->txRepo->findOneByCompanyImportSourceExternalId(
                $dto->companyId,
                $dto->importSource,
                $dto->externalId,
            );
        }

        if ($existingTransaction instanceof CashTransaction) {
            $update = function () use ($existingTransaction, $dto, $counterparty, $company): CashTransaction {
                $this->settlementLifecycle->lockCompany($company);
                $this->settlementLifecycle->lock($existingTransaction);
                $this->transactions->assertNotLockedForCompany($company, $existingTransaction->getOccurredAt());
                $this->settlementLifecycle->changing($existingTransaction, $existingTransaction->getCounterparty()?->getId() !== $dto->counterpartyId);
                $changed = false;

                if ($dto->description !== $existingTransaction->getDescription()) {
                    $existingTransaction->setDescription($dto->description);
                    $changed = true;
                }

                $existingCounterparty = $existingTransaction->getCounterparty();
                $existingCounterpartyId = $existingCounterparty?->getId();

                if (null !== $dto->counterpartyId) {
                    if ($existingCounterpartyId !== $dto->counterpartyId) {
                        $existingTransaction->setCounterparty($counterparty);
                        $changed = true;
                    }
                } elseif (null !== $existingCounterparty) {
                    $existingTransaction->setCounterparty(null);
                    $changed = true;
                }

                if ($changed) {
                    $this->entityManager->flush();
                }

                return $existingTransaction;
            };

            return $callerOwnsTransaction ? $update() : $this->entityManager->wrapInTransaction($update);
        }

        // Создаём сущность транзакции
        $amount = $this->transactions->requireAmount($dto, $currency);
        $tx = new CashTransaction(
            $dto->idempotencyKey ?? Uuid::uuid4()->toString(),
            $company,
            $account,
            $dto->direction,
            $amount,
            $currency,
            $dto->occurredAt
        );

        // Опциональные связи
        $responsibilityPair = $this->responsibilityCenterResolver->resolveForCreate(
            $dto->companyId,
            $dto->projectDirectionId,
            $dto->responsibilityCenterId,
        );
        $projectDirection = $this->transactions->resolveProjectDirection($responsibilityPair->projectDirectionId, $dto->companyId);

        $tx
            ->setDescription($dto->description)
            ->setCounterparty($counterparty)
            ->setCashflowCategory($category)
            ->setProjectDirection($projectDirection)
            ->setResponsibilityCenterId($responsibilityPair->responsibilityCenterId);

        $tx->setImportSource($dto->importSource);
        $tx->setExternalId($dto->externalId);
        $tx->setDedupeHash($dto->dedupeHash);
        $tx->setRawData($dto->rawData ?? []);

        $this->transactions->applyVat($tx, $company, $dto->direction, $amount);

        $this->splitSynchronizer->sync($tx, CashTransactionSplitSource::MANUAL);

        // Транзакция, совпадение с плановым платежом и пересчёт остатков — один commit:
        // иначе сбой после первого flush оставлял транзакцию с непересчитанными остатками, а
        // повтор формы по ключу возвращал её как готовую.
        try {
            $write = function () use ($tx, $dto, $company, $account): CashTransaction {
                $this->settlementLifecycle->lockCompany($company);
                if (null !== $dto->idempotencyKey) {
                    $repeated = $this->txRepo->findOneByIdAndCompanyId($dto->idempotencyKey, $dto->companyId);
                    if (null !== $repeated) {
                        return $repeated;
                    }
                }
                $this->transactions->assertNotLockedForCompany($company, $dto->occurredAt);
                $this->recalculator->lockActiveAccounts($company, $account);
                $this->entityManager->persist($tx);
                $this->entityManager->flush(); // ← flush перед пересчётом обязателен

                $from = $dto->occurredAt->setTime(0, 0);
                $to = new \DateTimeImmutable('today');
                // MCP уже держит блокировку пересчёта счёта. Берём её до плана и здесь.
                $this->recalculator->recalcRange($company, $from, $to, [(string) $account->getId()]);
                if (null !== $this->paymentPlanMatcher->matchForTransaction($tx)) {
                    $this->entityManager->flush();
                }

                return $tx;
            };
            $result = $callerOwnsTransaction ? $write() : $this->entityManager->wrapInTransaction($write);
        } catch (UniqueConstraintViolationException $exception) {
            if ($callerOwnsTransaction) {
                throw $exception;
            }
            // Две одновременные отправки одной формы: обе не нашли транзакцию по ключу,
            // вторая упёрлась в PK. Её результат — транзакция первой; сброс кэша повторяем —
            // первая могла упасть между commit и событием.
            $first = $this->concurrentlyCreated($dto, $exception);
            $this->eventDispatcher->dispatch(new CashTransactionsChanged($dto->companyId));

            return $first;
        }

        // После commit инвалидируем snapshot: виджеты dashboard читают агрегированные данные,
        // без инвалидации пользователь увидит устаревший слепок в пределах TTL.
        if (!$callerOwnsTransaction) {
            $this->eventDispatcher->dispatch(new CashTransactionsChanged((string) $company->getId()));
        }

        return $result;
    }

    /**
     * Транзакция, созданная параллельной отправкой той же формы. EntityManager после ошибки
     * flush закрыт — читаем свежим. Ключ чужой компании — не повтор: исключение пробрасывается.
     */
    private function concurrentlyCreated(CashTransactionDTO $dto, UniqueConstraintViolationException $exception): CashTransaction
    {
        $key = $dto->idempotencyKey;
        if (null === $key) {
            throw $exception;
        }

        $ownerCompanyId = $this->entityManager->getConnection()->fetchOne(
            'SELECT company_id FROM cash_transaction WHERE id = :id',
            ['id' => $key],
        );
        if (false === $ownerCompanyId || (string) $ownerCompanyId !== $dto->companyId) {
            throw $exception;
        }

        $this->managerRegistry->resetManager();
        $entityManager = $this->managerRegistry->getManager();
        \assert($entityManager instanceof EntityManagerInterface);

        $transaction = $entityManager->getRepository(CashTransaction::class)->findOneBy(['id' => $key, 'company' => $dto->companyId]);
        if (!$transaction instanceof CashTransaction) {
            throw $exception;
        }

        return $transaction;
    }
}
