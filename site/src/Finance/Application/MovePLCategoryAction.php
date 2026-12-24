<?php

declare(strict_types=1);

namespace App\Finance\Application;

use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryMoveDirection;
use App\Finance\Exception\PLCategoryMoveException;
use App\Finance\Repository\PLCategoryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * «Выше» / «Ниже»: меняет статью ОПиУ местами с соседней статьёй того же родителя.
 *
 * Принадлежность статьи компании проверяет вызывающий контроллер.
 */
final readonly class MovePLCategoryAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private PLCategoryRepository $categories,
    ) {
    }

    /**
     * @throws PLCategoryMoveException статья уже крайняя
     */
    public function __invoke(PLCategory $category, string $companyId, PLCategoryMoveDirection $direction): void
    {
        $this->em->wrapInTransaction(function () use ($category, $companyId, $direction): void {
            $siblings = $this->categories->findSiblingsForUpdate($category, $companyId);
            $index = array_search($category, $siblings, true);
            $neighbour = false === $index ? null : ($siblings[$index + (PLCategoryMoveDirection::UP === $direction ? -1 : 1)] ?? null);
            if (null === $neighbour) {
                throw PLCategoryMoveException::atEdge($category->getName(), $direction);
            }

            if (!self::isEvenlyNumbered($siblings)) {
                foreach ($siblings as $i => $sibling) {
                    $sibling->setSortOrder(($i + 1) * PLCategoryRepository::SORT_ORDER_STEP);
                }
            }

            $sortOrder = $category->getSortOrder();
            $category->setSortOrder($neighbour->getSortOrder());
            $neighbour->setSortOrder($sortOrder);
        });
    }

    /**
     * Одинаковый шаг между соседями: повторы и пропуски перед обменом перенумеровываются.
     *
     * @param list<PLCategory> $siblings
     */
    private static function isEvenlyNumbered(array $siblings): bool
    {
        $step = $siblings[1]->getSortOrder() - $siblings[0]->getSortOrder();
        for ($i = 1, $count = \count($siblings); $i < $count; ++$i) {
            if ($step <= 0 || $siblings[$i]->getSortOrder() - $siblings[$i - 1]->getSortOrder() !== $step) {
                return false;
            }
        }

        return true;
    }
}
