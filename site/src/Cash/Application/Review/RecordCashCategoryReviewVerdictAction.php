<?php

declare(strict_types=1);

namespace App\Cash\Application\Review;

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
 * Вердикт проверяющего: «Верно» (`$categoryId` null или равен текущей статье) или «Исправить».
 *
 * Строка ищется в периоде, который видел проверяющий (`$periodTo` из формы). Исправление идёт через
 * `UpdateCashTransactionAction` — закрытый период, перевод, мультиразбивка обрабатываются как в форме
 * правки; его транзакция вложена в эту, статья и вердикт коммитятся вместе. Блокировки: проверка
 * компании (advisory) → операция (`FOR UPDATE` до чтения). Повторное решение меняет только «стало»
 * открытого вердикта.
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
     * @param string $seenVersion `CashCategoryReviewRow::categoryVersion()` с экрана; другая сейчас — отказ, а не вердикт по невиденному
     */
    public function __invoke(string $companyId, string $transactionId, string $userId, ?string $categoryId, \DateTimeImmutable $periodTo, string $seenVersion): CashCategoryReviewVerdict
    {
        Assert::uuid($companyId);
        Assert::uuid($userId);
        Assert::nullOrUuid($categoryId);

        return $this->entityManager->wrapInTransaction(function () use ($companyId, $transactionId, $userId, $categoryId, $periodTo, $seenVersion): CashCategoryReviewVerdict {
            CloseCashCategoryReviewAction::lock($this->entityManager, $companyId);
            $tx = $this->transactions->findOneByIdAndCompanyId($transactionId, $companyId)
                ?? throw CashCategoryReviewTransactionNotFoundException::forId($transactionId);
            // Операция блокируется и перечитывается до чтения строки и сборки DTO: иначе правка, закоммиченная
            // между ними, была бы перезаписана старыми суммой, счётом и назначением.
            $this->settlementLifecycle->lock($tx);
            $row = $this->findRow($companyId, $transactionId, $periodTo);
            if ($row->categoryVersion() !== $seenVersion) {
                throw CashCategoryReviewStateException::categoryChanged();
            }

            $correct = null !== $categoryId && $categoryId !== $row->categoryId;
            if ($correct) {
                $this->assertSelectable($companyId, $categoryId);
                $this->changeCategory($tx, $categoryId);
            } elseif (CashCategorySource::NONE === $row->source) {
                throw CashCategoryReviewStateException::categoryRequired();
            }
            $after = $correct ? $categoryId : $row->categoryId;
            // Время — после правки: её запись истории не должна оказаться «позже вердикта».
            $now = $this->clock->now();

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
            $this->entityManager->flush();

            return $item->getVerdict();
        });
    }

    private function findRow(string $companyId, string $transactionId, \DateTimeImmutable $periodTo): CashCategoryReviewRow
    {
        $now = $this->clock->now();
        $rows = $this->query->rows(
            $companyId,
            $this->query->periodFrom($companyId, $now),
            // Сервер не даёт форме сдвинуть конец периода ближе отставания на commit.
            min($periodTo, $this->query->periodTo($now)),
            $this->query->materiality($companyId, $now),
        );
        foreach ($rows as $row) {
            if ($row->transactionId === $transactionId) {
                return $row;
            }
        }
        throw CashCategoryReviewStateException::notInReview();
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
