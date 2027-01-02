<?php

declare(strict_types=1);

namespace App\Cash\Application\Transaction;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\CashTransactionResponsibilityCenterResolver;
use App\Cash\Application\Service\Document\CashTransactionToDocumentService;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class UpdateCashTransactionAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly \App\Cash\Application\Service\CashSettlementSourceLifecycle $settlementLifecycle,
        private readonly CashTransactionService $transactions,
        private readonly DailyBalanceRecalculator $recalculator,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly CashTransactionResponsibilityCenterResolver $responsibilityCenterResolver,
        private readonly CashTransactionSplitSynchronizer $splitSynchronizer,
        private readonly CashTransactionToDocumentService $documents,
        private readonly PaymentPlanMatcher $paymentPlanMatcher,
    ) {
    }

    /**
     * Редактирование транзакции.
     * Пересчитываем минимально возможный диапазон (с минимальной из старой/новой даты).
     *
     * @param list<\App\Company\Application\DTO\FinancialResponsibilityCenterProjectDTO>|null $pairs
     */
    public function __invoke(CashTransaction $tx, CashTransactionDTO $dto, bool $batch = false, bool $clearPair = false, ?array $pairs = null): CashTransaction
    {
        $this->transactions->assertStandaloneTransaction($tx);

        $plRevalued = false;
        $result = $this->entityManager->wrapInTransaction(function () use ($tx, $dto, &$plRevalued, $batch, $clearPair, $pairs): CashTransaction {
            $this->settlementLifecycle->lockCompany($tx->getCompany());
            $this->settlementLifecycle->lockWithComposition($tx);

            $this->transactions->assertStandaloneTransaction($tx);

            $company = $tx->getCompany();
            $oldAccount = $tx->getMoneyAccount();
            $oldDate = $tx->getOccurredAt();
            $oldCurrency = $tx->getCurrency();
            $oldDirection = $tx->getDirection();

            // --- Безопасность: нельзя править/переносить транзакцию в закрытый период
            $this->transactions->assertNotLockedForCompany($company, $oldDate);
            $this->transactions->assertNotLockedForCompany($company, $dto->occurredAt);

            $companyId = (string) $company->getId();
            $account = $this->transactions->resolveAccount($dto->moneyAccountId, $companyId);
            $currency = $this->transactions->resolveCurrencyForAccount($dto->currency, $account);

            $currentMoney = \App\Shared\Domain\ValueObject\Money::fromString($tx->getAmount(), $tx->getCurrency());
            $amount = $this->transactions->requireAmount($dto, $currency);
            $newMoney = \App\Shared\Domain\ValueObject\Money::fromString($amount, $currency);
            if ($tx->getSplits()->count() > 1 && (
                !$currentMoney->equals($newMoney)
                || $tx->getCashflowCategory()?->getId() !== $dto->cashflowCategoryId
            )) {
                throw new \App\Cash\Exception\CashTransactionMultiSplitException();
            }

            // Поля, по которым план сопоставляется с фактом; правка остального (описание, статья,
            // контрагент) связь не перепроверяет и заново не сопоставляет — иначе снялись бы связи,
            // созданные по прежним правилам, а снятая правкой разбивки (решение D2) вернулась бы.
            $matchFieldsChanged = !$currentMoney->equals($newMoney) || $tx->getMoneyAccount()->getId() !== $account->getId() || $tx->getDirection() !== $dto->direction || $tx->getOccurredAt()->format('Y-m-d') !== $dto->occurredAt->format('Y-m-d');
            if ($matchFieldsChanged) {
                $this->recalculator->lockActiveAccounts($company, $oldAccount, $account);
            }
            $materialChange = $matchFieldsChanged || $tx->getCounterparty()?->getId() !== $dto->counterpartyId;
            $this->settlementLifecycle->changing($tx, $materialChange);

            if ($oldDirection !== $dto->direction) {
                foreach ($tx->getDocuments() as $document) {
                    if ($document->isDeleted() || DocumentStatus::ACTIVE !== $document->getStatus() || DocumentType::MARKETPLACE_PL === $document->getType()) {
                        continue;
                    }
                    foreach ($document->getOperations() as $line) {
                        if (bccomp($line->getAmount(), '0', 2) > 0 && $line->getCategory()?->getFlow()->isRefundFor($dto->direction)) {
                            throw new \DomainException('Смена направления создаст отдельное сторно. Сначала проверьте документ ОПиУ и связь с оплатой.');
                        }
                    }
                }
            }

            // Обновляем поля
            $tx->setMoneyAccount($account)
                ->setDirection($dto->direction)
                ->setAmount($amount)
                ->setCurrency($currency)
                ->setOccurredAt($dto->occurredAt)
                ->setDescription($dto->description);

            $counterparty = $this->transactions->resolveCounterparty($dto->counterpartyId, $companyId);
            $category = $this->transactions->resolveCategory($dto->cashflowCategoryId, $companyId);
            $responsibilityPair = $this->responsibilityCenterResolver->resolveChangedPairForUpdate(
                $companyId,
                $tx->getProjectDirection()?->getId(),
                $tx->getResponsibilityCenterId(),
                $dto->projectDirectionId ?? $tx->getProjectDirection()?->getId(),
                $dto->responsibilityCenterId ?? $tx->getResponsibilityCenterId(),
                $pairs,
            );
            $projectDirection = null !== $responsibilityPair
                ? $this->transactions->resolveProjectDirection($responsibilityPair->projectDirectionId, $companyId)
                : $tx->getProjectDirection();
            $responsibilityCenterId = null !== $responsibilityPair
                ? $responsibilityPair->responsibilityCenterId
                : $tx->getResponsibilityCenterId();

            $tx->setCounterparty($counterparty)
                ->setCashflowCategory($category)
                ->setProjectDirection($clearPair ? null : $projectDirection)
                ->setResponsibilityCenterId($clearPair ? null : $responsibilityCenterId);

            // Разнесение не меняет сумму, направление или НДС выписки.
            if (!$batch) {
                $this->transactions->applyVat($tx, $company, $dto->direction, $amount);
            }

            $wasSalary = $tx->includesSalaryPayment();
            $this->splitSynchronizer->sync($tx, CashTransactionSplitSource::MANUAL);
            $this->documents->assertSalaryReclassification($tx, $wasSalary);

            if ($batch) {
                // Общий пересчёт по счетам и одно событие принадлежат AssignCashTransactionsAction.
                return $tx;
            }

            // Сохраняем изменения
            $this->entityManager->flush(); // ← flush перед пересчётом обязателен

            // Минимальный диапазон пересчёта: от min(старая дата, новая дата) до сегодня
            $from = min($dto->occurredAt, $oldDate)->setTime(0, 0);
            $to = (new \DateTimeImmutable('today'))->setTime(0, 0);

            // После обновления пересчитываем факты по затронутым счетам, а затем инвалидируем snapshot,
            // чтобы следующий запрос dashboard гарантированно строился на новой версии данных.
            // Это защищает от ситуации, когда расчёт уже завершился, но API ещё отдаёт кэш старой версии.
            // Пересчёт по старому счёту (на случай переноса даты/суммы/направления)
            $this->recalculator->recalcRange($company, $from, $to, [(string) $oldAccount->getId()]);

            // Если счёт изменили — пересчитываем и по новому счёту
            if ($oldAccount->getId() !== $account->getId()) {
                $this->recalculator->recalcRange($company, $from, $to, [(string) $account->getId()]);
            }

            // Платёжный календарь: связь, переставшая подходить после правки сумм, счёта, направления
            // или даты, снимается (план снова ждёт оплату), затем операция сопоставляется заново — как
            // при создании. План блокируется после пересчёта счёта, в том же порядке, что в
            // AddCashTransactionAction. flush() после снятия обязателен: кандидаты и занятость плана
            // читаются из БД. Пока держим блокировку снятого плана, занятых кандидатов не ждём —
            // иначе две блокировки планов в произвольном порядке дают дедлок с календарём.
            if ($matchFieldsChanged) {
                $released = $this->paymentPlanMatcher->releaseIfStale($tx);
                if ($released) {
                    $this->entityManager->flush();
                }
                if (null !== $this->paymentPlanMatcher->matchForTransaction($tx, skipLockedPlans: $released)) {
                    $this->entityManager->flush();
                }
            }

            // Документы ОПиУ валютной операции стоят в регистре по курсу ЦБ на дату оплаты, а направление
            // отличает оплату от возврата: сменились дата, валюта или направление — дни этих документов
            // пересчитываются в той же транзакции.
            $plRevalued = $oldCurrency !== $currency
                || $oldDirection !== $dto->direction
                || (FiatCurrency::RUB->value !== $currency && $oldDate->format('Y-m-d') !== $dto->occurredAt->format('Y-m-d'));
            if ($plRevalued) {
                foreach ($tx->getDocuments() as $document) {
                    // В регистре только активные: черновик закрытого периода правке не мешает.
                    if (!$document->isDeleted() && DocumentStatus::ACTIVE === $document->getStatus()) {
                        // Пересчитывается день документа, а он бывает раньше оплаты: закрытый период не меняется.
                        $this->transactions->assertNotLockedForCompany($company, $document->getDate());
                        $this->documents->updatePlRegister($document);
                    }
                }
            }

            return $tx;
        });
        if ($plRevalued) {
            $this->documents->invalidatePlRegisterCache((string) $tx->getCompany()->getId());
        }
        if (!$batch) {
            $this->eventDispatcher->dispatch(new CashTransactionsChanged((string) $tx->getCompany()->getId()));
        }

        return $result;
    }
}
