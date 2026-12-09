<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Review\CashCategoryReviewRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Еженедельная проверка статей ДДС (docs/tasks/cash-category-review/plan.md).
 */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions/review', name: 'cash_category_review_index', methods: ['GET'])]
final class CashCategoryReviewIndexController extends AbstractController
{
    private const RECENT_REVIEWS = 5;

    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashCategoryReviewQuery $query,
        private readonly CashCategoryReviewRepository $reviews,
        private readonly CashflowCategoryRepository $categories,
        private readonly AuditContextProvider $auditContextProvider,
        private readonly ClockInterface $clock,
        private readonly CashflowCategoryTreeBuilder $treeBuilder,
    ) {
    }

    #[IsGranted(ModuleAccess::FINANCE_READ)]
    public function __invoke(): Response
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        $now = $this->clock->now();
        $from = $this->query->periodFrom($companyId, $now);
        // Конец периода фиксируется при открытии экрана и уходит в формы: что придёт позже — в следующую проверку.
        $to = $this->query->periodTo($now);
        $materiality = $this->query->materiality($companyId, $now);
        $rows = $to > $from ? $this->query->rows($companyId, $from, $to, $materiality) : [];
        $categories = $this->selectableCategories($this->categories->findTreeByCompany($company));

        return $this->render('cash/category_review/index.html.twig', [
            'rows' => $rows,
            'periodFrom' => $from,
            'periodTo' => $to,
            'materiality' => $materiality,
            'decidedCount' => count(array_filter($rows, static fn ($row): bool => $row->isDecided())),
            'accuracy' => $this->query->accuracy($companyId, $now),
            'recentReviews' => $this->reviews->findRecent($companyId, self::RECENT_REVIEWS),
            'categoryOptions' => $this->categoryOptions($categories),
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
