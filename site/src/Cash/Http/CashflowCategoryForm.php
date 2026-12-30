<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Api\Request\CashflowCategoryFormRequest;
use App\Cash\Api\Response\CashflowCategoryCard;
use App\Cash\Api\Response\CashflowCategoryFormOptions;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Form\Transaction\CashflowCategoryType;
use App\Cash\Infrastructure\Query\CashflowCategoryListQuery;
use App\Cash\Infrastructure\Query\CashflowCategoryUsageQuery;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Entity\Company;
use App\Finance\Entity\PLCategory;
use App\Finance\Facade\PLCategoryFacade;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/** Форма статьи ДДС для JSON API: варианты, карточка и разбор запроса. Запрос защищает CashApiCsrfListener. */
final readonly class CashflowCategoryForm
{
    public function __construct(
        private FormFactoryInterface $forms,
        private CashflowCategoryPage $page,
        private CashflowCategoryRepository $categories,
        private PLCategoryFacade $plCategories,
        private CashflowCategoryUsageQuery $usage,
    ) {
    }

    /** @param string $requestedParent «Добавить вложенную» из списка: неподходящий родитель не подставляется */
    public function options(Company $company, ?CashflowCategory $category = null, string $requestedParent = ''): CashflowCategoryFormOptions
    {
        $parents = $this->parents($company, $category);
        $parentId = null;
        foreach ($parents as $parent) {
            if ($parent->getId() === $requestedParent && $parent->canHaveRegularChildren()) {
                $parentId = $requestedParent;
            }
        }

        return new CashflowCategoryFormOptions(
            CashflowCategoryTreeBuilder::flat($parents),
            array_map(static fn (PLCategory $item): array => ['id' => (string) $item->getId(), 'name' => $item->getName(), 'level' => $item->getLevel()], $this->plCategoryChoices($company)),
            $parentId,
        );
    }

    public function card(Company $company, CashflowCategory $category): CashflowCategoryCard
    {
        $id = (string) $category->getId();
        $usage = ($this->usage)((string) $company->getId(), $id)[$id] ?? null;

        return new CashflowCategoryCard(
            id: $id,
            name: $category->getName(),
            code: $category->getCode(),
            description: $category->getDescription(),
            status: $category->getStatus()->value,
            flowKind: $category->getEffectiveFlowKind(),
            sort: $category->getSort(),
            parentId: $category->getParent()?->getId(),
            parentName: $category->getParent()?->getName(),
            allowPlDocument: $category->isAllowPlDocument(),
            plCategoryId: $category->getPlCategory()?->getId(),
            system: $category->isSystem(),
            parentLocked: self::parentLocked($category),
            blockedReason: CashflowCategoryListQuery::blockedReason($category, $usage),
            transactions: $usage->transactions ?? 0,
            form: $this->options($company, $category),
        );
    }

    /** @return FormInterface<CashflowCategory> отправленная форма: поля уже записаны в $category */
    public function submit(Company $company, CashflowCategory $category, CashflowCategoryFormRequest $request): FormInterface
    {
        $system = $category->isSystem();
        $locked = self::parentLocked($category);
        $form = $this->forms->create(CashflowCategoryType::class, $category, [
            'parents' => $this->parents($company, $category),
            'plCategories' => $this->plCategoryChoices($company),
            'allow_flow_kind_edit' => !$locked,
            'protected_system_fields' => $system,
            'lock_parent' => $locked,
            'csrf_protection' => false,
        ]);

        // Закрытые поля форма не содержит: присланное в них значение отклоняется как лишнее поле.
        $own = ['name' => $request->name, 'code' => $request->code, 'sort' => $request->sort];
        $placement = ['parent' => $request->parentId, 'flowKind' => $request->flowKind];
        $given = static fn (mixed $value): bool => null !== $value;

        return $form->submit([
            'description' => $request->description,
            'status' => $request->status,
            'allowPlDocument' => $request->allowPlDocument,
            'plCategory' => $request->plCategoryId,
        ] + ($system ? array_filter($own, $given) : $own) + ($locked ? array_filter($placement, $given) : $placement));
    }

    /** Системная статья и статья базового дерева остаются на месте вместе с видом деятельности. */
    private static function parentLocked(CashflowCategory $category): bool
    {
        return $category->isSystem() || null !== $category->getGroupCode();
    }

    /** @return list<CashflowCategory> */
    private function parents(Company $company, ?CashflowCategory $category): array
    {
        return null !== $category && $category->isSystem() ? [] : $this->page->regularParentChoices($this->categories->findTreeByCompany($company), $category);
    }

    /** @return list<PLCategory> */
    private function plCategoryChoices(Company $company): array
    {
        return array_values($this->plCategories->findTreeEntitiesByCompanyId((string) $company->getId()));
    }
}
