<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

use App\Cash\Application\DTO\CashCategoryReviewGroup;
use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\DTO\CashCategoryReviewRow;
use App\Cash\Application\Service\AiCategorization\CashCategoryAiCheckGate;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Review\CashCategoryReviewItemKind;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Review\CashCategoryReviewRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Проверка статей ДДС за месяц (docs/tasks/cash-category-monthly-review/plan.md).
 */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions/review', name: 'cash_category_review_index', methods: ['GET'])]
final class CashCategoryReviewIndexController extends AbstractController
{
    /** Показать и решённые; по умолчанию — только нерешённые. */
    public const SHOW_ALL = 'all';
    private const RECENT_REVIEWS = 5;
    private const PER_PAGE = 50;
    private const GROUPS = 20;

    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashCategoryReviewQuery $query,
        private readonly CashCategoryReviewRepository $reviews,
        private readonly CashflowCategoryRepository $categories,
        private readonly AuditContextProvider $auditContextProvider,
        private readonly ClockInterface $clock,
        private readonly CashflowCategoryTreeBuilder $treeBuilder,
        private readonly CashCategoryAiCheckGate $aiCheckGate,
    ) {
    }

    #[IsGranted(ModuleAccess::FINANCE_READ)]
    public function __invoke(Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        $now = $this->clock->now();
        $months = CashCategoryReviewMonth::choices($now);
        $month = CashCategoryReviewMonth::fromKey($request->query->get('month'), $now) ?? $months[0];
        $closed = $this->query->isClosed($companyId, $month);
        $materiality = $this->query->materiality($companyId, $now);
        $rows = $closed ? [] : $this->query->rows($companyId, $month, $materiality);
        // Очередь раньше выборки: страницы режут готовый список.
        usort($rows, static fn (CashCategoryReviewRow $a, CashCategoryReviewRow $b): int => (CashCategoryReviewItemKind::QUEUE !== $a->kind) <=> (CashCategoryReviewItemKind::QUEUE !== $b->kind));
        $showAll = self::SHOW_ALL === $request->query->get('show');
        $visible = $showAll ? $rows : array_values(array_filter($rows, static fn (CashCategoryReviewRow $row): bool => !$row->isDecided()));
        $kindCounts = array_count_values(array_map(static fn (CashCategoryReviewRow $row): string => $row->kind->value, $visible));
        $page = max(1, $request->query->getInt('page', 1));
        // Одна строка — ответ экрану с JS после её решения (CashCategoryReviewBackParams).
        $only = $request->query->get('row');
        $pager = new Pagerfanta(new ArrayAdapter(null === $only ? $visible : array_values(array_filter($rows, static fn (CashCategoryReviewRow $row): bool => $row->transactionId === $only))));
        // После вердикта последняя страница может исчезнуть — показать предыдущую, а не 404.
        $pager->setNormalizeOutOfRangePages(true)->setMaxPerPage(self::PER_PAGE)->setCurrentPage(null === $only ? $page : 1);
        $categories = $this->selectableCategories($this->categories->findTreeByCompany($company));

        $pageRows = iterator_to_array($pager->getCurrentPageResults(), false);
        $groups = array_slice(CashCategoryReviewGroup::fromRows($rows), 0, self::GROUPS);
        $categoryOptions = $this->categoryOptions($categories);
        $selectable = array_fill_keys(array_column(array_filter($categoryOptions, static fn (array $option): bool => !$option['disabled']), 'id'), true);

        return $this->render('cash/category_review/index.html.twig', [
            'rows' => $pageRows,
            'total' => count($rows),
            'showAll' => $showAll,
            'page' => null === $only ? $pager->getCurrentPage() : $page,
            'suggestions' => array_map(static fn (CashCategoryReviewRow $row): array => $row->suggestions($selectable), $pageRows),
            'groupSuggestions' => array_map(static fn (CashCategoryReviewGroup $group): array => $group->suggestions($selectable), $groups),
            'pager' => $pager,
            'groups' => $groups,
            'kindCounts' => $kindCounts,
            'month' => $month,
            'months' => $months,
            'closed' => $closed,
            'aiCheckRefusal' => $this->aiCheckGate->refusal($companyId),
            'aiCheckStats' => $this->query->aiCheckStats($companyId, $month),
            'totals' => $this->query->monthTotals($companyId, $month),
            'materiality' => $materiality,
            'decidedCount' => count(array_filter($rows, static fn (CashCategoryReviewRow $row): bool => $row->isDecided())),
            'accuracy' => $this->query->accuracy($companyId, $now),
            'recentReviews' => $this->reviews->findRecent($companyId, self::RECENT_REVIEWS),
            'correctedAmounts' => $this->query->correctedAmounts($companyId),
            'categoryOptions' => $categoryOptions,
            // Дерево для виджета «Статья ДДС» (partials/_dds_tree_picker) — одно на все строки.
            'categoryTree' => $this->treeBuilder->build($categories),
            'reviewId' => Uuid::uuid7()->toString(),
            'currentUserId' => $this->auditContextProvider->getActorUserId(),
        ]);
    }

    /**
     * Активные несистемные статьи в порядке дерева.
     *
     * @param list<CashflowCategory>|array<CashflowCategory> $categories
     *
     * @return list<CashflowCategory>
     */
    private function selectableCategories(array $categories): array
    {
        return array_values(array_filter(
            $categories,
            static fn (CashflowCategory $category): bool => CashflowCategoryStatus::ACTIVE === $category->getStatus() && !$category->isSystem(),
        ));
    }

    /**
     * Option'ы select'а под виджетом; группу выбрать нельзя — как в форме операции.
     *
     * @param list<CashflowCategory> $categories
     *
     * @return list<array{id: string, label: string, disabled: bool}>
     */
    private function categoryOptions(array $categories): array
    {
        $options = [];
        foreach ($categories as $category) {
            $options[] = [
                'id' => (string) $category->getId(),
                'label' => str_repeat("\u{a0}\u{a0}", $category->getLevel() - 1).$category->getName(),
                'disabled' => !$category->getChildren()->isEmpty(),
            ];
        }

        return $options;
    }
}
