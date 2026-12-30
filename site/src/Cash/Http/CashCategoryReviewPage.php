<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Api\Response\CashCategoryReviewGroupResponse;
use App\Cash\Api\Response\CashCategoryReviewResponse;
use App\Cash\Api\Response\CashCategoryReviewRowResponse;
use App\Cash\Application\DTO\CashCategoryMateriality;
use App\Cash\Application\DTO\CashCategoryMonthTotal;
use App\Cash\Application\DTO\CashCategoryReviewAccuracy;
use App\Cash\Application\DTO\CashCategoryReviewGroup;
use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\DTO\CashCategoryReviewRow;
use App\Cash\Application\Service\AiCategorization\CashCategoryAiCheckGate;
use App\Cash\Entity\Review\CashCategoryReview;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Review\CashCategoryReviewItemKind;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Exception\CashCategoryReviewStateException;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Review\CashCategoryReviewRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Entity\Company;
use App\Shared\Audit\AuditContextProvider;
use Psr\Clock\ClockInterface;

/** Состояние проверки статей ДДС: одно для страницы и для ответа на решение. */
final readonly class CashCategoryReviewPage
{
    private const RECENT_REVIEWS = 5;
    private const PER_PAGE = 50;
    private const GROUPS = 20;

    public function __construct(
        private CashCategoryReviewQuery $query,
        private CashCategoryReviewRepository $reviews,
        private CashflowCategoryRepository $categories,
        private CashCategoryAiCheckGate $aiCheckGate,
        private AuditContextProvider $audit,
        private ClockInterface $clock,
    ) {
    }

    /** Месяц из изменяющего запроса; недоступный — отказ, а не другой месяц. */
    public function month(string $key): CashCategoryReviewMonth
    {
        return CashCategoryReviewMonth::fromKey($key, $this->clock->now()) ?? throw CashCategoryReviewStateException::stale();
    }

    public function monthOrLast(?string $key): CashCategoryReviewMonth
    {
        $now = $this->clock->now();

        return CashCategoryReviewMonth::fromKey($key, $now) ?? CashCategoryReviewMonth::choices($now)[0];
    }

    /** Страница списка. */
    public function page(Company $company, CashCategoryReviewMonth $month, int $page, bool $showAll): CashCategoryReviewResponse
    {
        return $this->build($company, $month, static fn (CashCategoryReviewRow $row): bool => $showAll || !$row->isDecided(), $page);
    }

    /**
     * Состояние после решения: только эти операции (выпавших из проверки в ответе нет).
     *
     * @param list<string> $ids
     */
    public function operations(Company $company, CashCategoryReviewMonth $month, array $ids): CashCategoryReviewResponse
    {
        return $this->build($company, $month, static fn (CashCategoryReviewRow $row): bool => \in_array($row->transactionId, $ids, true), 1);
    }

    /**
     * Активные несистемные статьи для дерева выбора. Группа без действующих вложенных не показывается:
     * выбрать её нельзя, а в дереве она выглядела бы обычной статьёй.
     *
     * @return list<CashflowCategory>
     */
    public function categories(Company $company): array
    {
        $visible = array_filter(
            $this->categories->findTreeByCompany($company),
            static fn (CashflowCategory $category): bool => CashflowCategoryStatus::ACTIVE === $category->getStatus() && !$category->isSystem(),
        );
        do {
            $before = \count($visible);
            $parents = array_fill_keys(array_map(static fn (CashflowCategory $category): string => (string) $category->getParent()?->getId(), $visible), true);
            $visible = array_filter($visible, static fn (CashflowCategory $category): bool => $category->getChildren()->isEmpty() || isset($parents[(string) $category->getId()]));
        } while (\count($visible) < $before);

        return array_values($visible);
    }

    /** @param callable(CashCategoryReviewRow): bool $visible */
    private function build(Company $company, CashCategoryReviewMonth $month, callable $visible, int $page): CashCategoryReviewResponse
    {
        $companyId = (string) $company->getId();
        $now = $this->clock->now();
        $closed = $this->query->isClosed($companyId, $month);
        $materiality = $this->query->materiality($companyId, $now);
        $rows = $closed ? [] : $this->query->rows($companyId, $month, $materiality);
        // Очередь раньше выборки: страницы режут готовый список.
        usort($rows, static fn (CashCategoryReviewRow $a, CashCategoryReviewRow $b): int => (CashCategoryReviewItemKind::QUEUE !== $a->kind) <=> (CashCategoryReviewItemKind::QUEUE !== $b->kind));
        $list = array_values(array_filter($rows, $visible));
        // Решения могли убрать последнюю страницу — показать предыдущую.
        $page = min($page, max(1, (int) ceil(\count($list) / self::PER_PAGE)));
        $selectable = [];
        foreach ($this->categories($company) as $category) {
            if ($category->getChildren()->isEmpty()) {
                $selectable[(string) $category->getId()] = true;
            }
        }
        $userId = $this->audit->getActorUserId();
        $aiCheck = $this->query->aiCheckStats($companyId, $month);
        $correctedAmounts = $this->query->correctedAmounts($companyId);

        return new CashCategoryReviewResponse([
            'month' => $month->key(),
            'months' => array_map(static fn (CashCategoryReviewMonth $choice): array => ['key' => $choice->key(), 'label' => $choice->label()], CashCategoryReviewMonth::choices($now)),
            'closed' => $closed,
            'items' => array_map(
                static fn (CashCategoryReviewRow $row): array => (new CashCategoryReviewRowResponse($row, $selectable, $userId))->toArray(),
                \array_slice($list, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            ),
            'total' => \count($list),
            'page' => $page,
            'limit' => self::PER_PAGE,
            'counts' => ['queue' => self::counts($rows, CashCategoryReviewItemKind::QUEUE), 'sample' => self::counts($rows, CashCategoryReviewItemKind::SAMPLE)],
            'groups' => array_map(
                static fn (CashCategoryReviewGroup $group): array => (new CashCategoryReviewGroupResponse($group, $selectable))->toArray(),
                \array_slice(CashCategoryReviewGroup::fromRows($rows), 0, self::GROUPS),
            ),
            'materiality' => [
                'threshold' => $materiality->threshold,
                'source' => $materiality->source->value,
                'auto_threshold' => $materiality->autoThreshold,
                'top_size' => CashCategoryMateriality::TOP_SIZE,
            ],
            'ai_check' => ['refusal' => $this->aiCheckGate->refusal($companyId), 'checked' => $aiCheck->checked, 'disagreed' => $aiCheck->disagreed],
            'totals' => array_map(static fn (CashCategoryMonthTotal $line): array => [
                'category' => $line->categoryName,
                'direction' => $line->direction->value,
                'amount' => $line->amount,
                'average' => $line->average,
            ], $this->query->monthTotals($companyId, $month)),
            'accuracy' => array_map(static fn (CashCategoryReviewAccuracy $line): array => [
                'source' => $line->source->label(),
                'checked' => $line->checked,
                'confirmed' => $line->confirmed,
                'percent' => $line->percent(),
            ], $this->query->accuracy($companyId, $now)),
            'accuracy_days' => CashCategoryReviewQuery::ACCURACY_DAYS,
            'history' => array_map(static fn (CashCategoryReview $review): array => [
                'id' => $review->getId(),
                'period_from' => $review->getPeriodFrom()->format('Y-m-d'),
                'period_to' => $review->getPeriodTo()->format('Y-m-d'),
                'closed_at' => $review->getClosedAt()->format(\DATE_ATOM),
                'checked' => $review->getCheckedCount(),
                'corrected' => $review->getCorrectedCount(),
                'corrected_amount' => $correctedAmounts[$review->getId()] ?? null,
                'self_checked' => $review->getSelfCheckedCount(),
            ], $this->reviews->findRecent($companyId, self::RECENT_REVIEWS)),
        ]);
    }

    /**
     * @param list<CashCategoryReviewRow> $rows
     *
     * @return array{total: int, pending: int}
     */
    private static function counts(array $rows, CashCategoryReviewItemKind $kind): array
    {
        $own = array_filter($rows, static fn (CashCategoryReviewRow $row): bool => $kind === $row->kind);

        return ['total' => \count($own), 'pending' => \count(array_filter($own, static fn (CashCategoryReviewRow $row): bool => !$row->isDecided()))];
    }
}
