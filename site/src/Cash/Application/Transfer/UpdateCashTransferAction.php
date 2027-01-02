<?php

declare(strict_types=1);

namespace App\Cash\Application\Transfer;

use App\Cash\Application\DTO\UpdateCashTransferCommand;
use App\Cash\Application\DTO\UpdateCashTransferResult;
use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\Transfer\CashTransferGuard;
use App\Cash\Application\Service\Transfer\EffectiveExchangeRateCalculator;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Exception\CashTransferConcurrentModificationException;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Shared\Domain\ValueObject\Money;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Правка перевода между счетами на месте: ID агрегата и обеих ног сохраняются.
 *
 * Точка входа сценария — владеет транзакцией. Блокировка: строка cash_transfer
 * FOR UPDATE; обычная правка ног запрещена, поэтому она сериализует правку пары.
 */
final readonly class UpdateCashTransferAction
{
    public function __construct(
        private CashTransferRepository $transferRepository,
        private MoneyAccountRepository $moneyAccountRepository,
        private CashTransferGuard $guard,
        private EffectiveExchangeRateCalculator $rateCalculator,
        private AutoRuleDispatchGuard $autoRuleDispatchGuard,
        private DailyBalanceRecalculator $recalculator,
        private EventDispatcherInterface $eventDispatcher,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(UpdateCashTransferCommand $command): UpdateCashTransferResult
    {
        if (!Uuid::isValid($command->companyId) || !Uuid::isValid($command->transferId)) {
            throw new \DomainException('Перевод не найден.');
        }

        // Preflight вне транзакции: ожидаемый отказ (период, счёт, версия) не
        // закрывает EntityManager, и контроллер может показать форму с ошибкой.
        // Решение «изменений нет» здесь не принимается: identity map может быть
        // устаревшей, no-op решает только apply() после блокировки и refresh().
        $preflight = $this->transferRepository->findOneByIdAndCompanyId($command->transferId, $command->companyId)
            ?? throw new \DomainException('Перевод не найден.');
        // Контроллер мог загрузить агрегат раньше: сравнение с устаревшей
        // identity map дало бы ложный конфликт версии.
        $this->refreshPair($preflight);
        $this->plan($command, $preflight, false);

        $result = $this->autoRuleDispatchGuard->suppress(
            fn (): UpdateCashTransferResult => $this->entityManager->wrapInTransaction(
                fn (): UpdateCashTransferResult => $this->apply($command),
            ),
        );

        if ($result->changed) {
            // Redis/cache mutation happens only after the database transaction commits.
            $this->eventDispatcher->dispatch(new CashTransactionsChanged($command->companyId));
        }

        return $result;
    }

    private function apply(UpdateCashTransferCommand $command): UpdateCashTransferResult
    {
        // Порядок блокировок: компания → агрегат → ноги. FOR SHARE строки компании
        // держит закрытие периода (UPDATE companies.finance_lock_before) до commit
        // правки, а refresh() ниже читает уже закоммиченную дату закрытия.
        $this->entityManager->getConnection()->executeQuery(
            'SELECT id FROM companies WHERE id = :companyId FOR SHARE',
            ['companyId' => $command->companyId],
        );
        $transfer = $this->transferRepository->findOneByIdAndCompanyIdForUpdate($command->transferId, $command->companyId)
            ?? throw new \DomainException('Перевод не найден.');
        // Preflight уже загрузил агрегат; запрос FOR UPDATE не перезаписывает
        // управляемую сущность, поэтому перечитываем состояние под блокировкой —
        // иначе проверки сравнили бы устаревшие данные.
        $source = $transfer->getSourceTransaction();
        $target = $transfer->getTargetTransaction();
        // Ноги тоже блокируются: прочие писатели отвергают ногу перевода проверкой
        // без блокировки, строки ног закрывают это окно. Порядок: агрегат → ноги по UUID.
        $this->entityManager->getConnection()->executeQuery(
            'SELECT id FROM cash_transaction WHERE company_id = :companyId AND id IN (:sourceId, :targetId) ORDER BY id FOR UPDATE',
            ['companyId' => $command->companyId, 'sourceId' => (string) $source->getId(), 'targetId' => (string) $target->getId()],
        );
        $this->refreshPair($transfer);
        $this->entityManager->refresh($transfer->getCompany());

        $plan = $this->plan($command, $transfer, true);
        if (null === $plan) {
            return new UpdateCashTransferResult($transfer->getId(), false);
        }

        $company = $transfer->getCompany();
        $oldOccurredAt = $source->getOccurredAt()->setTime(0, 0);
        $oldAccountIds = [(string) $source->getMoneyAccount()->getId(), (string) $target->getMoneyAccount()->getId()];
        $transferBefore = $this->snapshotTransfer($transfer);
        $sourceBefore = $this->snapshotLeg($source);
        $targetBefore = $this->snapshotLeg($target);

        $this->changeLeg($source, $plan->sourceAccount, $plan->sourceAmount, $plan->occurredAt, $command->description, CashflowCategory::CODE_TECHNICAL_OUT);
        $this->changeLeg($target, $plan->targetAccount, $plan->targetAmount, $plan->occurredAt, $command->description, CashflowCategory::CODE_TECHNICAL_IN);
        $transfer->amend(
            $plan->rate?->value(),
            $plan->rate?->baseCurrency()->value,
            $plan->rate?->quoteCurrency()->value,
            $plan->rate?->date(),
            $plan->rate?->source(),
        );

        // Запись агрегата пишется всегда: правка перевода видна в его истории,
        // даже если FX-поля не изменились (перевод в одной валюте).
        $this->persistAudit($command, CashTransfer::class, $transfer->getId(), $transferBefore, $this->snapshotTransfer($transfer), true);
        $this->persistAudit($command, CashTransaction::class, (string) $source->getId(), $sourceBefore, $this->snapshotLeg($source));
        $this->persistAudit($command, CashTransaction::class, (string) $target->getId(), $targetBefore, $this->snapshotLeg($target));
        $this->entityManager->flush();

        $accountIds = array_values(array_unique([
            ...$oldAccountIds,
            (string) $plan->sourceAccount->getId(),
            (string) $plan->targetAccount->getId(),
        ]));
        sort($accountIds, \SORT_STRING);
        $from = min($oldOccurredAt, $plan->occurredAt);
        foreach ($accountIds as $accountId) {
            $this->recalculator->recalcRange(
                $company,
                $from,
                (new \DateTimeImmutable('today'))->setTime(0, 0),
                [$accountId],
            );
        }

        return new UpdateCashTransferResult($transfer->getId(), true);
    }

    /**
     * Проверяет команду против текущего состояния перевода.
     *
     * null — перевод уже в запрошенном состоянии: повтор той же правки (двойной
     * submit, retry) — no-op даже с устаревшей версией.
     *
     * $locked — вызов под блокировкой: счета перечитываются из БД, чтобы
     * архивирование счёта после preflight не прошло мимо проверки.
     */
    private function plan(UpdateCashTransferCommand $command, CashTransfer $transfer, bool $locked): ?CashTransferAmendment
    {
        $source = $transfer->getSourceTransaction();
        $target = $transfer->getTargetTransaction();
        if ($transfer->isDeleted()) {
            throw new \DomainException('Удалённый перевод редактировать нельзя.');
        }
        if ($source->isDeleted() || $target->isDeleted()) {
            throw new \DomainException('Состояние ног перевода нарушено; правка остановлена.');
        }
        // Технические статьи документов ОПиУ не порождают; распределённая сумма на
        // ноге — нарушенное состояние, и менять сумму под ней нельзя.
        if ($source->getAllocatedAmount() > 0 || $target->getAllocatedAmount() > 0) {
            throw new \DomainException('По операции перевода есть распределённые документы ОПиУ; правка остановлена.');
        }

        $sourceAccount = $this->requireAccount($command->sourceAccountId, $command->companyId, 'Счёт списания не найден.');
        $targetAccount = $this->requireAccount($command->targetAccountId, $command->companyId, 'Счёт назначения не найден.');
        if ($locked) {
            $this->entityManager->refresh($sourceAccount);
            $this->entityManager->refresh($targetAccount);
        }
        $occurredAt = $command->occurredAt->setTime(0, 0);
        // Калькулятор строго проверяет сырой ввод (положительность, знаки после
        // запятой, пара валют), как при создании; округления до проверки нет.
        $rate = $this->rateCalculator->calculate(
            $command->sourceAmount,
            $sourceAccount->getCurrency(),
            $command->targetAmount,
            $targetAccount->getCurrency(),
            $occurredAt,
        );
        $sourceAmount = $this->normalizeAmount($command->sourceAmount, $sourceAccount);
        $targetAmount = $this->normalizeAmount($command->targetAmount, $targetAccount);

        if ($this->isSameState($source, $sourceAccount, $sourceAmount, $occurredAt, $command->description)
            && $this->isSameState($target, $targetAccount, $targetAmount, $occurredAt, $command->description)) {
            return null;
        }

        if (!hash_equals($transfer->getVersionToken(), $command->expectedVersion)) {
            throw new CashTransferConcurrentModificationException('Перевод изменён другим пользователем. Откройте его заново и повторите правку.');
        }

        $company = $transfer->getCompany();
        if ($locked) {
            $this->recalculator->lockActiveAccounts($company, $source->getMoneyAccount(), $target->getMoneyAccount(), $sourceAccount, $targetAccount);
        }
        $this->guard->assertPeriodIsOpen($company, $source->getOccurredAt());
        $this->guard->assertPeriodIsOpen($company, $occurredAt);
        $this->guard->assertAccounts($sourceAccount, $targetAccount, $occurredAt);

        return new CashTransferAmendment($sourceAccount, $targetAccount, $sourceAmount, $targetAmount, $occurredAt, $rate);
    }

    private function refreshPair(CashTransfer $transfer): void
    {
        $this->entityManager->refresh($transfer);
        $this->entityManager->refresh($transfer->getSourceTransaction());
        $this->entityManager->refresh($transfer->getTargetTransaction());
    }

    private function changeLeg(
        CashTransaction $leg,
        MoneyAccount $account,
        string $amount,
        \DateTimeImmutable $occurredAt,
        ?string $description,
        string $expectedCategoryCode,
    ): void {
        $category = $leg->getSingleSplitCategory();
        if (null === $category || $expectedCategoryCode !== $category->getSystemCode()) {
            throw new \DomainException('Состояние ног перевода нарушено; правка остановлена.');
        }

        $leg
            ->setMoneyAccount($account)
            ->setCurrency($account->getCurrency())
            ->setAmount($amount)
            ->setOccurredAt($occurredAt)
            ->setBookedAt($occurredAt)
            ->setDescription($description);
        // Строка с той же категорией переиспользуется (меняется сумма, source сохраняется).
        $leg->replaceSplits([
            new CashTransactionSplit($leg, $category, $amount, CashTransactionSplitSource::MANUAL),
        ]);
    }

    private function isSameState(
        CashTransaction $leg,
        MoneyAccount $account,
        string $amount,
        \DateTimeImmutable $occurredAt,
        ?string $description,
    ): bool {
        return (string) $leg->getMoneyAccount()->getId() === (string) $account->getId()
            && 0 === bccomp($leg->getAmount(), $amount, 2)
            && $leg->getOccurredAt()->format('Y-m-d') === $occurredAt->format('Y-m-d')
            && $leg->getDescription() === $description;
    }

    private function requireAccount(string $accountId, string $companyId, string $message): MoneyAccount
    {
        if (!Uuid::isValid($accountId)) {
            throw new \DomainException($message);
        }

        return $this->moneyAccountRepository->findOneByIdAndCompanyId($accountId, $companyId)
            ?? throw new \DomainException($message);
    }

    private function normalizeAmount(string $amount, MoneyAccount $account): string
    {
        // Ввод уже проверен калькулятором курса: здесь только каноническая форма.
        return Money::fromString($amount, $account->getCurrency())->toDecimalString();
    }

    /**
     * @return array<string, ?string>
     */
    private function snapshotTransfer(CashTransfer $transfer): array
    {
        return [
            'effectiveRate' => $transfer->getEffectiveRate(),
            'rateBaseCurrency' => $transfer->getRateBaseCurrency(),
            'rateQuoteCurrency' => $transfer->getRateQuoteCurrency(),
            'rateDate' => $transfer->getRateDate()?->format('Y-m-d'),
            'rateSource' => $transfer->getRateSource(),
        ];
    }

    /**
     * @return array<string, ?string>
     */
    private function snapshotLeg(CashTransaction $leg): array
    {
        return [
            'moneyAccountId' => (string) $leg->getMoneyAccount()->getId(),
            'amount' => $leg->getAmount(),
            'currency' => $leg->getCurrency(),
            'occurredAt' => $leg->getOccurredAt()->format('Y-m-d'),
            'description' => $leg->getDescription(),
        ];
    }

    /**
     * @param array<string, ?string> $before
     * @param array<string, ?string> $after
     */
    private function persistAudit(
        UpdateCashTransferCommand $command,
        string $entityClass,
        string $entityId,
        array $before,
        array $after,
        bool $always = false,
    ): void {
        $diff = [];
        foreach ($after as $field => $value) {
            if ($before[$field] !== $value) {
                $diff[$field] = [$before[$field], $value];
            }
        }
        if ([] === $diff && !$always) {
            return;
        }

        $this->entityManager->persist(new AuditLog(
            $command->companyId,
            $entityClass,
            $entityId,
            AuditLogAction::UPDATE,
            $diff,
            $command->actorUserId,
        ));
    }
}
