<?php

declare(strict_types=1);

namespace App\Cash\Application\Review;

use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\DTO\CashCategoryReviewRow;
use App\Cash\Application\Service\CashSettlementSourceLifecycle;
use App\Cash\Application\Service\Transaction\CashTransactionCategoryChanger;
use App\Cash\Enum\Review\CashCategoryReviewVerdict;
use App\Cash\Exception\CashCategoryReviewStateException;
use App\Cash\Exception\CashCategoryReviewTransactionNotFoundException;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Review\CashCategoryReviewItemRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Webmozart\Assert\Assert;

/**
 * Отменить решение по операции незакрытой проверки: операция снова не решена.
 *
 * «Исправлено» — вернуть статью «было»; запись решения остаётся (смена статьи делает её недействующей) и хранит
 * снимок первого решения — источник и выборка от этой отмены не зависят. «Верно» — запись удаляется, статья не меняется.
 * Блокировки — как у {@see RecordCashCategoryReviewVerdictAction}.
 */
final class UndoCashCategoryReviewVerdictAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CashCategoryReviewQuery $query,
        private readonly CashCategoryReviewItemRepository $items,
        private readonly CashTransactionRepository $transactions,
        private readonly CashTransactionCategoryChanger $categoryChanger,
        private readonly CashSettlementSourceLifecycle $settlementLifecycle,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @param string $seenVersion `CashCategoryReviewRow::decisionVersion()` с экрана; другая сейчас — отказ */
    public function __invoke(string $companyId, string $transactionId, string $seenVersion, CashCategoryReviewMonth $month): void
    {
        Assert::uuid($companyId);
        Assert::uuid($transactionId);

        $this->entityManager->wrapInTransaction(function () use ($companyId, $transactionId, $seenVersion, $month): void {
            CloseCashCategoryReviewAction::lock($this->entityManager, $companyId);
            $tx = $this->transactions->findOneByIdAndCompanyId($transactionId, $companyId)
                ?? throw CashCategoryReviewTransactionNotFoundException::forId($transactionId);
            $this->settlementLifecycle->lock($tx);
            if ($this->query->isClosed($companyId, $month)) {
                throw CashCategoryReviewStateException::monthClosed();
            }
            $row = array_find(
                $this->query->rows($companyId, $month, $this->query->materiality($companyId, $this->clock->now())),
                static fn (CashCategoryReviewRow $row): bool => $row->transactionId === $transactionId,
            ) ?? throw CashCategoryReviewStateException::notInReview();
            if ($row->decisionVersion() !== $seenVersion) {
                throw CashCategoryReviewStateException::categoryChanged();
            }
            $item = $this->items->findOpenForTransaction($companyId, $transactionId);
            if (null === $item || !$row->isDecided()) {
                throw CashCategoryReviewStateException::nothingToUndo();
            }

            if (CashCategoryReviewVerdict::CORRECTED === $item->getVerdict()) {
                $this->categoryChanger->change($tx, $item->getCategoryBeforeId());
            } else {
                $this->entityManager->remove($item);
            }
            $this->entityManager->flush();
        });
    }
}
