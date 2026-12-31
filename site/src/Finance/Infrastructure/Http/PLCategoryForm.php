<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Http;

use App\Company\Entity\Company;
use App\Finance\Api\Request\PLCategoryFormRequest;
use App\Finance\Api\Response\PLCategoryCard;
use App\Finance\Api\Response\PLCategoryFormOptions;
use App\Finance\Application\Service\PLCategoryFormulas;
use App\Finance\Entity\PLCategory;
use App\Finance\Form\PLCategoryFormType;
use App\Finance\Infrastructure\Query\PLCategoryUsageQuery;
use App\Finance\Repository\PLCategoryRepository;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/** Форма статьи ОПиУ для JSON API: варианты, карточка и разбор запроса. Запрос защищает DocumentJournalApiSubscriber. */
final readonly class PLCategoryForm
{
    public function __construct(
        private FormFactoryInterface $forms,
        private PLCategoryRepository $categories,
        private PLCategoryUsageQuery $usage,
        private PLCategoryExitLinks $exitLinks,
        private PLCategoryFormulas $formulas,
    ) {
    }

    /** @param string $requestedParent «Добавить вложенную» из списка: чужой или слишком глубокий родитель не подставляется */
    public function newOptions(Company $company, string $requestedParent): PLCategoryFormOptions
    {
        $tree = $this->categories->findTreeByCompany($company);
        $parents = self::parents($tree, null);
        $found = array_any($parents, static fn (PLCategory $parent): bool => $parent->getId() === $requestedParent);

        return self::options($tree, $parents, $found ? $requestedParent : null);
    }

    public function card(Company $company, PLCategory $category): PLCategoryCard
    {
        $id = (string) $category->getId();
        $tree = $this->categories->findTreeByCompany($company);
        $usage = ($this->usage)((string) $company->getId(), $id)[$id] ?? null;
        $blocked = null !== $usage && $usage->isUsed();

        return new PLCategoryCard(
            id: $id,
            name: $category->getName(),
            code: $category->getCode(),
            parentId: $category->getParent()?->getId(),
            sortOrder: $category->getSortOrder(),
            type: $category->getType(),
            flow: $category->getFlow(),
            expenseType: $category->getExpenseType(),
            format: $category->getFormat(),
            weightInParent: $category->getWeightInParent(),
            formula: $category->getFormula(),
            calcOrder: $category->getCalcOrder(),
            blockedReason: $blocked ? $usage->summary().'. '.$usage->advice() : null,
            exitLinks: $blocked ? $this->exitLinks->build($id, $usage, true) : [],
            usedInFormulas: $this->formulas->usedIn($tree)[$category->getCode() ?? ''] ?? [],
            form: self::options($tree, self::parents($tree, $category), null),
        );
    }

    /**
     * @param PLCategory|null $current null — новая статья: место среди соседних назначает сервер
     *
     * @return FormInterface<PLCategory> отправленная форма: поля уже записаны в $category
     */
    public function submit(Company $company, PLCategory $category, PLCategoryFormRequest $request, ?PLCategory $current = null): FormInterface
    {
        $form = $this->forms->create(PLCategoryFormType::class, $category, [
            'parents' => self::parents($this->categories->findTreeByCompany($company), $current),
            'expanded_choices' => true,
            'csrf_protection' => false,
        ]);
        $form->remove('isVisible');
        $fields = get_object_vars($request);
        unset($fields['id']);
        if (null === $current) {
            $form->remove('sortOrder');
            unset($fields['sortOrder']);
        }

        return $form->submit($fields);
    }

    /** @param FormInterface<PLCategory> $form */
    public static function errorResponse(FormInterface $form): JsonResponse
    {
        $fields = [];
        foreach ($form->getErrors(true) as $error) {
            $fields[$error->getOrigin()?->getName() ?? ''] ??= $error->getMessage();
        }
        $root = $fields[$form->getName()] ?? null;
        unset($fields[$form->getName()], $fields['']);

        return new JsonResponse(['error' => ['code' => 'validation_failed', 'message' => $root ?? 'Проверьте поля формы.', 'fields' => (object) $fields]], 422);
    }

    /**
     * Родители, под которыми ветка статьи останется в пределах вложенности. Нынешний родитель предлагается всегда:
     * иначе правка другого поля молча перенесла бы ветку в корень.
     *
     * @param PLCategory[] $tree
     *
     * @return list<PLCategory>
     */
    private static function parents(array $tree, ?PLCategory $category): array
    {
        $height = 0;
        foreach ($tree as $candidate) {
            if (null !== $category && $candidate->isDescendantOf($category)) {
                $height = max($height, $candidate->getLevel() - $category->getLevel());
            }
        }

        return array_values(array_filter($tree, static fn (PLCategory $candidate): bool => $candidate === $category?->getParent()
            || ($candidate !== $category
                && (null === $category || !$candidate->isDescendantOf($category))
                && $candidate->getLevel() + 1 + $height <= PLCategory::MAX_LEVEL)));
    }

    /**
     * @param PLCategory[] $tree
     * @param list<PLCategory> $parents
     */
    private static function options(array $tree, array $parents, ?string $parentId): PLCategoryFormOptions
    {
        $variables = [];
        foreach ($tree as $item) {
            if (null !== $item->getCode() && '' !== $item->getCode()) {
                $variables[] = ['name' => $item->getName(), 'code' => $item->getCode(), 'type' => $item->getType(), 'flow' => $item->getFlow()];
            }
        }

        return new PLCategoryFormOptions(
            array_map(static fn (PLCategory $item): array => ['id' => (string) $item->getId(), 'name' => $item->getName(), 'level' => $item->getLevel()], $parents),
            $variables,
            $parentId,
        );
    }
}
