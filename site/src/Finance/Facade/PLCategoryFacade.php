<?php

declare(strict_types=1);

namespace App\Finance\Facade;

use App\Company\Facade\CompanyFacade;
use App\Finance\DTO\PLCategoryDTO;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLFlow;
use App\Finance\Repository\PLCategoryRepository;

/**
 * Публичный API модуля Finance для других модулей.
 *
 * Возвращает scalar DTO — не Entity.
 * Модули Marketplace, Cash и др. используют только этот Facade,
 * не обращаясь к PLCategoryRepository напрямую.
 */
final class PLCategoryFacade
{
    public function __construct(
        private readonly PLCategoryRepository $repository,
        private readonly CompanyFacade $companyFacade,
    ) {
    }

    /**
     * Видимые строки ввода и только их предки для навигации.
     *
     * @return list<array{id:string,name:string,parentId:?string,code:?string,flow:string,selectable:bool}>
     */
    public function inputTree(string $companyId, ?PLFlow $flow = null): array
    {
        $tree = $this->getTreeByCompanyId($companyId);
        $byId = array_column($tree, null, 'id');
        $included = [];
        foreach ($tree as $row) {
            if (!$row->isVisible || PLCategoryType::LEAF_INPUT !== $row->type || (null !== $flow && $row->flow !== $flow)) {
                continue;
            }
            $included[$row->id] = true;
            for ($id = $row->parentId; null !== $id && isset($byId[$id]) && !isset($included[$id]); $id = $byId[$id]->parentId) {
                $included[$id] = false;
            }
        }
        $items = [];
        foreach ($tree as $row) {
            if (isset($included[$row->id])) {
                $items[] = ['id' => $row->id, 'name' => $row->name, 'parentId' => $row->parentId, 'code' => $row->code, 'flow' => $row->flow->value, 'selectable' => $included[$row->id]];
            }
        }

        return $items;
    }

    /**
     * Дерево категорий ОПиУ компании в порядке обхода.
     *
     * @return PLCategoryDTO[]
     */
    public function getTreeByCompanyId(string $companyId): array
    {
        $company = $this->companyFacade->findById($companyId);
        if (null === $company) {
            return [];
        }

        $entities = $this->repository->findTreeByCompany($company);

        return array_map(
            static fn ($cat) => new PLCategoryDTO(
                id: (string) $cat->getId(),
                name: $cat->getName(),
                level: $cat->getLevel(),
                parentId: $cat->getParent()?->getId(),
                sortOrder: $cat->getSortOrder(),
                code: $cat->getCode(),
                type: $cat->getType(),
                flow: $cat->getFlow(),
                isVisible: $cat->isVisible(),
            ),
            $entities,
        );
    }

    /**
     * Дерево сущностей для legacy-форм (EntityType) — использовать до миграции Loan на string $plCategoryId.
     *
     * @return PLCategory[]
     */
    public function findTreeEntitiesByCompanyId(string $companyId): array
    {
        $company = $this->companyFacade->findById($companyId);
        if (null === $company) {
            return [];
        }

        return $this->repository->findTreeByCompany($company);
    }

    /**
     * Найти одну категорию по ID с проверкой принадлежности компании.
     */
    public function findByIdAndCompany(string $categoryId, string $companyId): ?PLCategoryDTO
    {
        $company = $this->companyFacade->findById($companyId);
        if (null === $company) {
            return null;
        }

        $cat = $this->repository->find($categoryId);
        if (!$cat instanceof PLCategory || (string) $cat->getCompany()->getId() !== $companyId) {
            return null;
        }

        return new PLCategoryDTO(
            id: (string) $cat->getId(),
            name: $cat->getName(),
            level: $cat->getLevel(),
            parentId: $cat->getParent()?->getId(),
            sortOrder: $cat->getSortOrder(),
            code: $cat->getCode(),
            type: $cat->getType(),
            flow: $cat->getFlow(),
            isVisible: $cat->isVisible(),
        );
    }
}
