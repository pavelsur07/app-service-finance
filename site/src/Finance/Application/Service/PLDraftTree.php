<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Company\Entity\Company;
use App\Finance\Entity\PLCategory;
use Ramsey\Uuid\Uuid;

/** Копии с собственными коллекциями детей. setParent на shallow clone меняет исходное дерево. */
final class PLDraftTree
{
    /** @var list<PLCategory> */
    public readonly array $rows;
    public readonly PLCategory $draft;

    /** @param list<PLCategory> $tree */
    public function __construct(Company $company, array $tree, ?PLCategory $current, string $parentId)
    {
        $copies = [];
        foreach ($tree as $row) {
            $id = (string) $row->getId();
            $copies[$id] = (new PLCategory($id, $company))
                ->setName($row->getName())->setCode($row->getCode())->setType($row->getType())
                ->setFormat($row->getFormat())->setFlow($row->getFlow())->setExpenseType($row->getExpenseType())
                ->setWeightInParent($row->getWeightInParent())->setFormula($row->getFormula())
                ->setIsVisible($row->isVisible())->setCalcOrder($row->getCalcOrder())->setSortOrder($row->getSortOrder())
                ->setParent($copies[(string) $row->getParent()?->getId()] ?? null);
        }
        $id = $current?->getId() ?? Uuid::uuid7()->toString();
        $draft = $copies[$id] ??= (new PLCategory($id, $company))->setName('Новая статья');
        $parent = '' === $parentId ? null : ($copies[$parentId] ?? throw new \DomainException('Родитель не найден.'));
        if ($parent === $draft || $parent?->isDescendantOf($draft) || ($parent?->getLevel() ?? 0) >= PLCategory::MAX_LEVEL) {
            throw new \DomainException('Недопустимый родитель.');
        }
        $draft->setParent($parent);
        foreach ($copies as $copy) {
            if ($copy->getLevel() > PLCategory::MAX_LEVEL) {
                throw new \DomainException('Превышена глубина дерева.');
            }
        }
        $this->draft = $draft;
        $this->rows = array_values($copies);
    }
}
