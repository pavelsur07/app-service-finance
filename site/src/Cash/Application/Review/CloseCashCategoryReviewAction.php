<?php

declare(strict_types=1);

namespace App\Cash\Application\Review;

use App\Cash\Entity\Review\CashCategoryReview;
use App\Cash\Enum\Review\CashCategoryReviewVerdict;
use App\Cash\Exception\CashCategoryReviewStateException;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Review\CashCategoryReviewItemRepository;
use App\Cash\Repository\Review\CashCategoryReviewRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Webmozart\Assert\Assert;

/**
 * Закрыть проверку статей: у каждой строки очереди и выборки есть действующий вердикт.
 *
 * Ключ повтора — `$reviewId` из формы: повтор возвращает уже закрытую проверку. `$periodFrom` и
 * `$periodTo` — период, который видел проверяющий: операции, пришедшие после загрузки экрана, уходят в
 * следующую проверку; если начало сдвинулось (закрыли из другой вкладки), закрывать нечего.
 * К проверке привязываются вердикты её строк; открытые вердикты операций, выпавших из проверки
 * (удалена, стала переводом, попала в закрытый период), удаляются — проверять их больше нечего.
 */
final class CloseCashCategoryReviewAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CashCategoryReviewQuery $query,
        private readonly CashCategoryReviewRepository $reviews,
        private readonly CashCategoryReviewItemRepository $items,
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

    public function __invoke(string $companyId, string $reviewId, \DateTimeImmutable $periodFrom, \DateTimeImmutable $periodTo, string $userId): CashCategoryReview
    {
        Assert::uuid($companyId);
        Assert::uuid($reviewId);
        Assert::uuid($userId);

        return $this->entityManager->wrapInTransaction(function () use ($companyId, $reviewId, $periodFrom, $periodTo, $userId): CashCategoryReview {
            self::lock($this->entityManager, $companyId);
            $existing = $this->reviews->findOneForCompany($companyId, $reviewId);
            if (null !== $existing) {
                return $existing;
            }

            $now = $this->clock->now();
            $from = $this->query->periodFrom($companyId, $now);
            if ($from->format('Y-m-d H:i:s') !== $periodFrom->format('Y-m-d H:i:s')) {
                throw CashCategoryReviewStateException::periodMoved();
            }
            // Сервер не даёт форме сдвинуть конец периода ближе отставания на commit.
            $to = min($periodTo, $this->query->periodTo($now));
            if ($to <= $from) {
                throw CashCategoryReviewStateException::periodMoved();
            }
            $materiality = $this->query->materiality($companyId, $now);
            $undecided = 0;
            $inReview = [];
            foreach ($this->query->rows($companyId, $from, $to, $materiality) as $row) {
                $inReview[$row->transactionId] = true;
                if (!$row->isDecided()) {
                    ++$undecided;
                }
            }
            if ($undecided > 0) {
                throw CashCategoryReviewStateException::undecided($undecided);
            }

            $items = [];
            foreach ($this->items->findOpen($companyId) as $item) {
                if (isset($inReview[$item->getTransactionId()])) {
                    $items[] = $item;
                } else {
                    $this->entityManager->remove($item);
                }
            }
            $corrected = count(array_filter($items, static fn ($item): bool => CashCategoryReviewVerdict::CORRECTED === $item->getVerdict()));
            $selfChecked = count(array_filter($items, static fn ($item): bool => $item->isSelfCheck()));
            $review = new CashCategoryReview(
                $reviewId, $companyId, $from, $to, $userId, $now,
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
