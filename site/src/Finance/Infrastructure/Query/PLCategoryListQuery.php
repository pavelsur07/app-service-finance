<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Query;

use App\Company\Entity\Company;
use App\Finance\Api\Response\PLCategoryList;
use App\Finance\Api\Response\PLCategoryListItem;
use App\Finance\Application\Service\PLFormulaCodeChecker;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Infrastructure\Http\PLCategoryExitLinks;
use App\Finance\Repository\PLCategoryRepository;

/**
 * Список «Категории ОПиУ»: дерево компании, использование статей и проверка кодов в формулах.
 * Два запроса при любом числе статей.
 */
final readonly class PLCategoryListQuery
{
    public function __construct(
        private PLCategoryRepository $categories,
        private PLCategoryUsageQuery $usage,
        private PLFormulaCodeChecker $formulaCodes,
        private PLCategoryExitLinks $exitLinks,
    ) {
    }

    public function __invoke(Company $company): PLCategoryList
    {
        $tree = $this->categories->findTreeByCompany($company);
        $usage = ($this->usage)((string) $company->getId());

        $codes = array_values(array_filter(array_map(static fn (PLCategory $c): ?string => $c->getCode(), $tree)));
        $knownCodes = [...$codes, ...PLFormulaCodeChecker::FUNCTIONS];
        $usedIn = [];
        foreach ($tree as $category) {
            foreach ($this->formulaCodes->usedCodes((string) self::formula($category), $codes) as $code) {
                if ($code !== $category->getCode()) {
                    $usedIn[$code][] = $category->getName();
                }
            }
        }

        $items = [];
        foreach ($tree as $category) {
            $id = (string) $category->getId();
            $formula = self::formula($category);
            $used = $usage[$id] ?? null;
            $blocked = null !== $used && $used->isUsed();
            $items[] = new PLCategoryListItem(
                id: $id,
                parentId: $category->getParent()?->getId(),
                name: $category->getName(),
                type: $category->getType(),
                flow: $category->getFlow(),
                code: $category->getCode(),
                formula: $formula,
                unknownCodes: null === $formula ? [] : $this->formulaCodes->unknownCodes([$formula], $knownCodes),
                subtracted: (float) $category->getWeightInParent() < 0,
                canHaveChildren: PLCategoryType::KPI !== $category->getType() && $category->getLevel() < PLCategory::MAX_LEVEL,
                documentOperations: $used->documentOperations ?? 0,
                links: null === $used ? 0 : $used->cashflowCategories + $used->loans + $used->saleMappings,
                blockedReason: $blocked ? $used->summary().'. '.$used->advice() : null,
                exitLinks: $blocked ? $this->exitLinks->build($id, $used) : [],
                usedInFormulas: $usedIn[$category->getCode() ?? ''] ?? [],
            );
        }

        return new PLCategoryList($items);
    }

    private static function formula(PLCategory $category): ?string
    {
        $formula = trim((string) $category->getFormula());

        return '' === $formula || PLCategoryType::LEAF_INPUT === $category->getType() ? null : $formula;
    }
}
