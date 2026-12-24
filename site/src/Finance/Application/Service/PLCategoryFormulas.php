<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;

/**
 * Формулы дерева статей ОПиУ так, как их читает отчёт: только у итогов и показателей, без учёта регистра.
 */
final readonly class PLCategoryFormulas
{
    public function __construct(private PLFormulaCodeChecker $codes)
    {
    }

    /** Формула, по которой отчёт считает строку; у статьи ввода он её игнорирует. */
    public function formula(PLCategory $category): ?string
    {
        $formula = trim((string) $category->getFormula());

        return '' === $formula || PLCategoryType::LEAF_INPUT === $category->getType() ? null : $formula;
    }

    /**
     * Коды формулы, которых нет ни у одной статьи дерева.
     *
     * @param list<string> $codes коды статей дерева
     *
     * @return list<string>
     */
    public function unknownCodes(PLCategory $category, array $codes): array
    {
        $formula = $this->formula($category);

        return null === $formula ? [] : $this->codes->unknownCodes([self::normalized($formula)], $codes);
    }

    /**
     * Код статьи → названия статей, в формулах которых он есть.
     *
     * @param list<PLCategory> $tree
     *
     * @return array<string, list<string>>
     */
    public function usedIn(array $tree): array
    {
        $codes = self::codes($tree);
        $usedIn = [];
        foreach ($tree as $category) {
            $formula = $this->formula($category);
            if (null === $formula) {
                continue;
            }
            foreach ($this->codes->usedCodes(self::normalized($formula), $codes) as $code) {
                if ($code !== $category->getCode()) {
                    $usedIn[$code][] = $category->getName();
                }
            }
        }

        return $usedIn;
    }

    /**
     * @param list<PLCategory> $tree
     *
     * @return list<string>
     */
    public static function codes(array $tree): array
    {
        return array_values(array_filter(array_map(static fn (PLCategory $category): ?string => $category->getCode(), $tree)));
    }

    /** Регистр — как в Formula\Tokenizer; функции Formula\Evaluator — не коды, но только перед скобкой. */
    private static function normalized(string $formula): string
    {
        return (string) preg_replace('/(?<![\p{Lu}\p{N}_])(?:SUM|SAFE_DIV|IF)\s*\(/u', '(', mb_strtoupper($formula));
    }
}
