<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Finance\Engine\DependencyExtractor;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Formula\Parser;
use App\Finance\Formula\Tokenizer;

/**
 * Какие статьи ввода доходят до чистой прибыли или её распределения — по формулам дерева компании.
 * Справочная ветка («Выручка с СПП») в формулах не участвует и сюда не попадает.
 */
final readonly class ProfitCategories
{
    private const array ROOTS = ['NET_PROFIT', 'PROFIT_DISTR_TOTAL'];

    /**
     * @param list<PLCategory> $tree
     *
     * @return array<string, true>|null id статьи ввода => true; null — в дереве нет «Чистой прибыли»
     */
    public static function of(array $tree): ?array
    {
        $byCode = $children = [];
        foreach ($tree as $category) {
            if (null !== $category->getCode()) {
                $byCode[strtoupper($category->getCode())] = $category;
            }
            if (null !== $parent = $category->getParent()) {
                $children[(string) $parent->getId()][] = $category;
            }
        }
        if (!isset($byCode[self::ROOTS[0]])) {
            return null;
        }

        $leaves = $seen = [];
        $queue = array_values(array_intersect_key($byCode, array_flip(self::ROOTS)));
        while (null !== $category = array_pop($queue)) {
            $id = (string) $category->getId();
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if (PLCategoryType::LEAF_INPUT === $category->getType()) {
                $leaves[$id] = true;
            } elseif ($category->getType()->sumsChildren($category->getFormula())) {
                array_push($queue, ...($children[$id] ?? []));
            } else {
                foreach (self::codes((string) $category->getFormula()) as $code) {
                    if (isset($byCode[strtoupper($code)])) {
                        $queue[] = $byCode[strtoupper($code)];
                    }
                }
            }
        }

        return $leaves;
    }

    /** @return array<string> */
    private static function codes(string $formula): array
    {
        try {
            return (new DependencyExtractor())->extract((new Parser())->parse((new Tokenizer())->tokenize($formula)));
        } catch (\Throwable) {
            // Отчёт тоже считает статью с ошибочной формулой нулём и показывает предупреждение.
            return [];
        }
    }
}
