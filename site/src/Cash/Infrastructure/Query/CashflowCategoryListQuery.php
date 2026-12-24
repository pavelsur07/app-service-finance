<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Api\Response\CashflowCategoryList;
use App\Cash\Api\Response\CashflowCategoryListItem;
use App\Cash\Application\DTO\CashflowCategoryUsage;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Exception\CashflowCategoryInUseException;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Entity\Company;
use App\Finance\Facade\PLCategoryFacade;

/**
 * Список «Статьи ДДС»: дерево компании, использование статей и связь с ОПиУ.
 * Число запросов не зависит от числа статей.
 */
final readonly class CashflowCategoryListQuery
{
    public function __construct(
        private CashflowCategoryRepository $categories,
        private CashflowCategoryUsageQuery $usage,
        private PLCategoryFacade $plCategories,
    ) {
    }

    public function __invoke(Company $company): CashflowCategoryList
    {
        $companyId = (string) $company->getId();
        $tree = $this->categories->findTreeByCompany($company);
        $usage = ($this->usage)($companyId);

        $plNames = [];
        foreach ($this->plCategories->findTreeEntitiesByCompanyId($companyId) as $plCategory) {
            $plNames[(string) $plCategory->getId()] = $plCategory->getName();
        }

        $siblings = [];
        $position = [];
        foreach ($tree as $category) {
            $parentId = (string) $category->getParent()?->getId();
            $position[(string) $category->getId()] = \count($siblings[$parentId] ?? []);
            $siblings[$parentId][] = $category;
        }

        $items = [];
        foreach ($tree as $category) {
            $id = (string) $category->getId();
            $near = $siblings[(string) $category->getParent()?->getId()];
            $used = $usage[$id] ?? null;
            $items[] = new CashflowCategoryListItem(
                id: $id,
                parentId: $category->getParent()?->getId(),
                name: $category->getName(),
                flow: CashflowCategoryTreeBuilder::flow($category),
                flowKind: $category->getEffectiveFlowKind(),
                code: $category->getCode(),
                system: $category->isSystem(),
                disabled: CashflowCategoryStatus::DISABLED === $category->getStatus(),
                allowPlDocument: $category->isAllowPlDocument(),
                plCategoryName: $plNames[(string) $category->getPlCategory()?->getId()] ?? null,
                canHaveChildren: $category->canHaveRegularChildren(),
                canMoveUp: self::canSwap($category, $near[$position[$id] - 1] ?? null),
                canMoveDown: self::canSwap($category, $near[$position[$id] + 1] ?? null),
                transactions: $used->transactions ?? 0,
                deletedTransactions: $used->deletedTransactions ?? 0,
                links: null === $used ? 0 : $used->paymentPlans + $used->autoRules,
                blockedReason: self::blockedReason($category, $used),
            );
        }

        return new CashflowCategoryList($items);
    }

    private static function canSwap(CashflowCategory $category, ?CashflowCategory $neighbour): bool
    {
        return null !== $neighbour && !$category->isSystem() && !$neighbour->isSystem();
    }

    private static function blockedReason(CashflowCategory $category, ?CashflowCategoryUsage $usage): ?string
    {
        return $category->deleteRefusal()
            ?? (null !== $usage && $usage->isUsed() ? $usage->summary().' '.CashflowCategoryInUseException::ADVICE : null);
    }
}
