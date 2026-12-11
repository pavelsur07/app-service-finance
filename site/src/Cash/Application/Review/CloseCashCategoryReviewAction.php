<?php

declare(strict_types=1);

namespace App\Cash\Application\Review;

use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\Service\AiCategorization\CashCategoryAiCheckGate;
use App\Cash\Entity\Review\CashCategoryReview;
use App\Cash\Entity\Review\CashCategoryReviewItem;
use App\Cash\Enum\Review\CashCategoryReviewVerdict;
use App\Cash\Exception\CashCategoryReviewStateException;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Review\CashCategoryReviewItemRepository;
use App\Cash\Repository\Review\CashCategoryReviewRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Webmozart\Assert\Assert;

/**
 * Закрыть проверку статей за месяц: у каждой строки очереди и выборки есть действующий вердикт.
 *
 * Ключ повтора — `$reviewId` из формы: повтор возвращает уже закрытую проверку. Месяц, закрытый из другой
 * вкладки, второй раз не закрыть. К проверке привязываются вердикты её строк; вердикты других месяцев и
 * операций, выпавших из проверки (удалена, стала переводом), остаются открытыми.
 */
final class CloseCashCategoryReviewAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CashCategoryReviewQuery $query,
        private readonly CashCategoryReviewRepository $reviews,
        private readonly CashCategoryReviewItemRepository $items,
        private readonly CashCategoryAiCheckGate $aiCheckGate,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Блокировка проверки компании: вердикты и закрытие одного периода не идут параллельно.
     * Берётся первой, до блокировок операции.
     */
    public static function lock(EntityManagerInterface $entityManager, string $companyId): void
    {
        $entityManager->getConnection()->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtext(:namespace), hashtext(:companyId))',
            ['namespace' => 'cash_category_review', 'companyId' => $companyId],
        );
    }

    public function __invoke(string $companyId, string $reviewId, CashCategoryReviewMonth $month, string $userId): CashCategoryReview
    {
        Assert::uuid($companyId);
        Assert::uuid($reviewId);
        Assert::uuid($userId);

        return $this->entityManager->wrapInTransaction(function () use ($companyId, $reviewId, $month, $userId): CashCategoryReview {
            self::lock($this->entityManager, $companyId);
            $existing = $this->reviews->findOneForCompany($companyId, $reviewId);
            if (null !== $existing) {
                return $existing;
            }

            $now = $this->clock->now();
            if ($this->query->isClosed($companyId, $month)) {
                throw CashCategoryReviewStateException::monthClosed();
            }
            // Ответ, пришедший после закрытия, никто бы не увидел.
            if ($this->aiCheckGate->isWaiting($companyId)) {
                throw CashCategoryReviewStateException::aiCheckPending();
            }
            $materiality = $this->query->materiality($companyId, $now);
            $undecided = 0;
            $inReview = [];
            foreach ($this->query->rows($companyId, $month, $materiality) as $row) {
                $inReview[$row->transactionId] = true;
                if (!$row->isDecided()) {
                    ++$undecided;
                }
            }
            if ($undecided > 0) {
                throw CashCategoryReviewStateException::undecided($undecided);
            }

            $items = array_values(array_filter(
                $this->items->findOpen($companyId),
                static fn (CashCategoryReviewItem $item): bool => isset($inReview[$item->getTransactionId()]),
            ));
            $corrected = count(array_filter($items, static fn (CashCategoryReviewItem $item): bool => CashCategoryReviewVerdict::CORRECTED === $item->getVerdict()));
            $selfChecked = count(array_filter($items, static fn (CashCategoryReviewItem $item): bool => $item->isSelfCheck()));
            $review = new CashCategoryReview(
                $reviewId, $companyId, $month->start, $month->end(), $userId, $now,
                $materiality->threshold, $materiality->source,
                count($items), $corrected, $selfChecked,
            );
            $this->entityManager->persist($review);
            foreach ($items as $item) {
                $item->attachTo($reviewId);
            }
            $this->entityManager->flush();

            return $review;
        });
    }
}
