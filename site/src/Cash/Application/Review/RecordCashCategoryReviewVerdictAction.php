<?php

declare(strict_types=1);

namespace App\Cash\Application\Review;

use App\Cash\Application\DTO\CashCategoryReviewGroup;
use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\DTO\CashCategoryReviewRow;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Service\CashSettlementSourceLifecycle;
use App\Cash\Application\Transaction\UpdateCashTransactionAction;
use App\Cash\Entity\Review\CashCategoryReviewItem;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Review\CashCategoryReviewVerdict;
use App\Cash\Enum\Review\CashCategorySource;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Exception\CashCategoryReviewStateException;
use App\Cash\Exception\CashCategoryReviewTransactionNotFoundException;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Review\CashCategoryReviewItemRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Webmozart\Assert\Assert;

/**
 * Вердикт проверяющего по одной операции или группе: «Верно» (`$categoryId` null или равен текущей статье)
 * или «Исправить». Группа решается целиком: одна изменившаяся операция — отказ по всем.
 *
 * Исправление идёт через `UpdateCashTransactionAction` — закрытый период, перевод, мультиразбивка
 * обрабатываются как в форме правки; его транзакция вложена в эту, статьи и вердикты коммитятся вместе.
 * Блокировки: проверка компании (advisory) → операции по возрастанию ID (`FOR UPDATE` до чтения) →
 * остатки по возрастанию ID счёта.
 * Повторное решение меняет только «стало» открытого вердикта.
 */
final class RecordCashCategoryReviewVerdictAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CashCategoryReviewQuery $query,
        private readonly CashCategoryReviewItemRepository $items,
        private readonly CashTransactionRepository $transactions,
        private readonly CashflowCategoryRepository $categories,
        private readonly UpdateCashTransactionAction $updateTransaction,
        private readonly CashSettlementSourceLifecycle $settlementLifecycle,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, string> $seenVersions `CashCategoryReviewRow::categoryVersion()` с экрана по ID операции;
     *                                            другая сейчас — отказ, а не вердикт по невиденному
     *
     * @return list<CashCategoryReviewVerdict> в порядке `$seenVersions`, отсортированного по ID
     */
    public function __invoke(string $companyId, array $seenVersions, string $userId, ?string $categoryId, CashCategoryReviewMonth $month): array
    {
        Assert::uuid($companyId);
        Assert::uuid($userId);
        Assert::nullOrUuid($categoryId);
        Assert::allUuid(array_keys($seenVersions));
        Assert::countBetween($seenVersions, 1, CashCategoryReviewGroup::MAX_OPERATIONS);
        ksort($seenVersions);

        return $this->entityManager->wrapInTransaction(function () use ($companyId, $seenVersions, $userId, $categoryId, $month): array {
            CloseCashCategoryReviewAction::lock($this->entityManager, $companyId);
            $transactions = [];
            foreach (array_keys($seenVersions) as $transactionId) {
                $tx = $this->transactions->findOneByIdAndCompanyId($transactionId, $companyId)
                    ?? throw CashCategoryReviewTransactionNotFoundException::forId($transactionId);
                // Операция блокируется и перечитывается до чтения строки и сборки DTO: иначе правка, закоммиченная
                // между ними, была бы перезаписана старыми суммой, счётом и назначением.
                $this->settlementLifecycle->lock($tx);
                $transactions[$transactionId] = $tx;
            }
            $rows = $this->rows($companyId, $month);
            foreach ($seenVersions as $transactionId => $seenVersion) {
                $row = $rows[$transactionId] ?? throw CashCategoryReviewStateException::notInReview();
                if ($row->categoryVersion() !== $seenVersion) {
                    throw CashCategoryReviewStateException::categoryChanged();
                }
                if (CashCategorySource::NONE === $row->source && (null === $categoryId || $categoryId === $row->categoryId)) {
                    throw CashCategoryReviewStateException::categoryRequired();
                }
            }

            if (null !== $categoryId && [] !== array_filter(array_keys($transactions), static fn (string $id): bool => $categoryId !== $rows[$id]->categoryId)) {
                $this->assertSelectable($companyId, $categoryId);
            }
            // Правка блокирует остатки счёта до конца транзакции: счета — по порядку, как у переводов.
            $byAccount = $transactions;
            uasort($byAccount, static fn (CashTransaction $a, CashTransaction $b): int => strcmp((string) $a->getMoneyAccount()->getId(), (string) $b->getMoneyAccount()->getId()));
            foreach ($byAccount as $transactionId => $tx) {
                if (null !== $categoryId && $categoryId !== $rows[$transactionId]->categoryId) {
                    $this->changeCategory($tx, $categoryId);
                }
            }
            // Время — после правок: их записи истории не должны оказаться «позже вердикта».
            $now = $this->clock->now();

            $verdicts = [];
            foreach (array_keys($transactions) as $transactionId) {
                $row = $rows[$transactionId];
                $after = $categoryId ?? $row->categoryId;
                $item = $this->items->findOpenForTransaction($companyId, $transactionId);
                if (null === $item) {
                    $item = new CashCategoryReviewItem(
                        $companyId, $transactionId, $row->kind, $row->reasons, $row->source,
                        $row->categoryId, $after, $row->isSelfCheckFor($userId), $userId, $now,
                    );
                    $this->entityManager->persist($item);
                } else {
                    $item->decide($after, $row->isSelfCheckFor($userId), $userId, $now);
                }
                $verdicts[] = $item->getVerdict();
            }
            $this->entityManager->flush();

            return $verdicts;
        });
    }

    /** @return array<string, CashCategoryReviewRow> */
    private function rows(string $companyId, CashCategoryReviewMonth $month): array
    {
        if ($this->query->isClosed($companyId, $month)) {
            throw CashCategoryReviewStateException::monthClosed();
        }
        $rows = [];
        foreach ($this->query->rows($companyId, $month, $this->query->materiality($companyId, $this->clock->now())) as $row) {
            $rows[$row->transactionId] = $row;
        }

        return $rows;
    }

    /** Как у подсказки ИИ: действующая статья без вложенных, не системная («Не распределено» — не исправление). */
    private function assertSelectable(string $companyId, string $categoryId): void
    {
        $category = $this->categories->findOneByIdAndCompanyId($categoryId, $companyId);
        if (null === $category
            || CashflowCategoryStatus::ACTIVE !== $category->getStatus()
            || $category->isSystem()
            || !$category->getChildren()->isEmpty()) {
            throw CashCategoryReviewStateException::categoryUnavailable();
        }
    }

    private function changeCategory(CashTransaction $tx, string $categoryId): void
    {
        $dto = new CashTransactionDTO();
        $dto->companyId = (string) $tx->getCompany()->getId();
        $dto->moneyAccountId = (string) $tx->getMoneyAccount()->getId();
        $dto->currency = $tx->getCurrency();
        $dto->occurredAt = $tx->getOccurredAt();
        $dto->amount = $tx->getAmount();
        $dto->direction = $tx->getDirection();
        $dto->description = $tx->getDescription();
        $dto->counterpartyId = $tx->getCounterparty()?->getId();
        $dto->projectDirectionId = $tx->getProjectDirection()?->getId();
        $dto->responsibilityCenterId = $tx->getResponsibilityCenterId();
        $dto->cashflowCategoryId = $categoryId;

        // Проверка меняет только статью: НДС операции (в т. ч. ручной или из выписки) не пересчитывается.
        $vatRate = $tx->getVatRatePercent();
        $vatAmount = $tx->getVatAmount();
        ($this->updateTransaction)($tx, $dto);
        $tx->setVatRatePercent($vatRate);
        $tx->setVatAmount($vatAmount);
    }
}
