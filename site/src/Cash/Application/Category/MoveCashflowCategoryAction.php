<?php

declare(strict_types=1);

namespace App\Cash\Application\Category;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashflowCategoryMoveDirection;
use App\Cash\Exception\CashflowCategoryMoveException;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * «Выше» / «Ниже»: меняет статью ДДС местами с соседней статьёй того же родителя.
 *
 * Порядок системных статей не меняется никогда, поэтому обычная статья ходит только между двумя
 * ближайшими системными. Принадлежность статьи компании проверяет вызывающий контроллер.
 */
final readonly class MoveCashflowCategoryAction
{
    private const SORT_STEP = 10;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private CashflowCategoryRepository $categories,
    ) {
    }

    /**
     * @throws CashflowCategoryMoveException статья системная, крайняя или рядом системная
     */
    public function __invoke(CashflowCategory $category, CashflowCategoryMoveDirection $direction): void
    {
        $this->entityManager->wrapInTransaction(function () use ($category, $direction): void {
            $company = $category->getCompany();
            // Тот же порядок блокировок, что у формы, загрузки из JSON и эталона группы: дерево, затем строки.
            $this->categories->lockTree((string) $company->getId());
            $siblings = array_values(array_filter(
                $this->categories->lockTreeByCompany($company),
                static fn (CashflowCategory $candidate): bool => $candidate->getParent() === $category->getParent(),
            ));
            // Порядок списка — как в findTreeByCompany().
            usort($siblings, static fn (CashflowCategory $a, CashflowCategory $b): int => [$a->getSort(), (string) $a->getId()] <=> [$b->getSort(), (string) $b->getId()]);

            $this->swap($siblings, $category, $direction);
        });
    }

    /** @param list<CashflowCategory> $siblings */
    private function swap(array $siblings, CashflowCategory $category, CashflowCategoryMoveDirection $direction): void
    {
        $index = array_search($category, $siblings, true);
        if (false === $index) {
            throw CashflowCategoryMoveException::gone();
        }
        if ($category->isSystem()) {
            throw CashflowCategoryMoveException::system();
        }
        $target = $index + (CashflowCategoryMoveDirection::UP === $direction ? -1 : 1);
        $neighbour = $siblings[$target] ?? throw CashflowCategoryMoveException::atEdge($category->getName(), $direction);
        if ($neighbour->isSystem()) {
            throw CashflowCategoryMoveException::systemNeighbour($category->getName());
        }

        // Обычные статьи между ближайшими системными: [$first, $last].
        $first = $last = $index;
        while ($first > 0 && !$siblings[$first - 1]->isSystem()) {
            --$first;
        }
        while (isset($siblings[$last + 1]) && !$siblings[$last + 1]->isSystem()) {
            ++$last;
        }
        $run = \array_slice($siblings, $first, $last - $first + 1);
        $sorts = self::sorts(
            array_map(static fn (CashflowCategory $item): int => $item->getSort(), $run),
            isset($siblings[$first - 1]) ? $siblings[$first - 1]->getSort() : null,
            isset($siblings[$last + 1]) ? $siblings[$last + 1]->getSort() : null,
        );

        [$run[$index - $first], $run[$target - $first]] = [$neighbour, $category];
        foreach ($run as $i => $item) {
            $item->setSort($sorts[$i]);
        }
    }

    /**
     * Прежние номера, если они строго возрастают между системными статьями; иначе (одинаковые номера) —
     * новые в тех же границах.
     *
     * @param list<int> $sorts
     *
     * @return list<int>
     */
    private static function sorts(array $sorts, ?int $before, ?int $after): array
    {
        $previous = $before;
        $ordered = true;
        foreach ([...$sorts, ...(null === $after ? [] : [$after])] as $sort) {
            $ordered = $ordered && (null === $previous || $sort > $previous);
            $previous = $sort;
        }
        if ($ordered) {
            return $sorts;
        }

        $count = \count($sorts);
        $step = null === $before || null === $after ? self::SORT_STEP : min(self::SORT_STEP, intdiv($after - $before, $count + 1));
        if ($step < 1) {
            throw CashflowCategoryMoveException::noRoom();
        }
        $start = $before ?? (null === $after ? 0 : $after - ($count + 1) * $step);

        return array_map(static fn (int $i): int => $start + ($i + 1) * $step, array_keys($sorts));
    }
}
