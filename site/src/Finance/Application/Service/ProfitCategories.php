<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Formula\BinaryNode;
use App\Finance\Formula\FuncCallNode;
use App\Finance\Formula\Node;
use App\Finance\Formula\NumberNode;
use App\Finance\Formula\Parser;
use App\Finance\Formula\RefNode;
use App\Finance\Formula\Tokenizer;
use App\Finance\Formula\UnaryNode;
use App\Finance\Report\PlFormulaVariables;

/**
 * Какие статьи ввода доходят до чистой прибыли или её распределения и с каким множителем — по формулам
 * и весам дерева компании, как в PlReportCalculator. Справочная ветка («Выручка с СПП») в формулах
 * не участвует и сюда не попадает.
 *
 * Вклад — карта «id статьи ввода => множитель»; null — вклад не линейный (условие, ставка, деление на статью).
 *
 * @phpstan-type Parts array<string, float|null>
 */
final class ProfitCategories
{
    private const string PROFIT = 'NET_PROFIT';
    private const string DISTRIBUTION = 'PROFIT_DISTR_TOTAL';

    /** @var array<string, PLCategory> */
    private array $byCode = [];
    /** @var array<string, list<PLCategory>> */
    private array $children = [];
    /** @var list<string> */
    private array $inputs = [];
    /** @var array<string, Parts> */
    private array $done = [];
    /** @var array<string, true> статьи, которые сейчас разбираются */
    private array $open = [];
    private bool $cyclic = false;

    /** @param list<PLCategory> $tree */
    private function __construct(array $tree)
    {
        foreach ($tree as $category) {
            if (PLCategoryType::LEAF_INPUT === $category->getType()) {
                $this->inputs[] = (string) $category->getId();
            }
            if (null !== $category->getCode()) {
                $this->byCode[strtoupper($category->getCode())] = $category;
            }
            if (null !== $parent = $category->getParent()) {
                $this->children[(string) $parent->getId()][] = $category;
            }
        }
    }

    /**
     * @param list<PLCategory> $tree
     *
     * @return array<string, bool>|null id статьи ввода => входит ли ровно своей суммой; null — в дереве нет «Чистой прибыли»
     */
    public static function of(array $tree): ?array
    {
        $self = new self($tree);
        if (!isset($self->byCode[self::PROFIT])) {
            return null;
        }
        $distribution = $self->byCode[self::DISTRIBUTION] ?? null;
        // Распределение, уже учтённое в прибыли компании, второй раз не складывается.
        $parts = $self->category($self->byCode[self::PROFIT]) + (null === $distribution ? [] : $self->category($distribution));

        if ($self->cyclic) {
            // Отчёт по такому дереву не строится: ни одной статье верить нельзя.
            return array_fill_keys($self->inputs, false);
        }

        return array_map(
            static fn (?float $factor): bool => null !== $factor && abs($factor - 1) < 1e-9,
            array_filter($parts, static fn (?float $factor): bool => null === $factor || abs($factor) >= 1e-9),
        );
    }

    /** @return Parts */
    private function category(PLCategory $category): array
    {
        $id = (string) $category->getId();
        if (isset($this->done[$id])) {
            return $this->done[$id];
        }
        if (isset($this->open[$id])) {
            $this->cyclic = true;

            return [];
        }
        $this->open[$id] = true;
        if (PLCategoryType::LEAF_INPUT === $category->getType()) {
            return $this->done[$id] = [$id => 1.0];
        }
        $parts = [];
        if ($category->getType()->sumsChildren($category->getFormula())) {
            foreach ($this->children[$id] ?? [] as $child) {
                $parts = self::add($parts, self::scale($this->category($child), (float) $child->getWeightInParent()));
            }

            unset($this->open[$id]);

            return $this->done[$id] = $parts;
        }
        try {
            $parts = $this->node((new Parser())->parse((new Tokenizer())->tokenize((string) $category->getFormula())));
        } catch (\Throwable) {
            // Отчёт тоже считает статью с ошибочной формулой нулём и показывает предупреждение.
        }

        unset($this->open[$id]);

        return $this->done[$id] = $parts;
    }

    /** @return Parts */
    private function node(Node $node): array
    {
        if ($node instanceof RefNode) {
            if (PlFormulaVariables::isVariable($node->code)) {
                return [];
            }
            $category = $this->byCode[strtoupper($node->code)] ?? null;

            return null === $category ? [] : $this->category($category);
        }
        if ($node instanceof UnaryNode) {
            return self::scale($this->node($node->expr), -1);
        }
        if ($node instanceof BinaryNode) {
            $left = $this->node($node->left);
            $right = $this->node($node->right);
            $by = self::number($node->right);

            return match (true) {
                '+' === $node->op => self::add($left, $right),
                '-' === $node->op => self::add($left, self::scale($right, -1)),
                '*' === $node->op && null !== $by => self::scale($left, $by),
                '*' === $node->op && null !== self::number($node->left) => self::scale($right, self::number($node->left)),
                // Деление на ноль отчёт считает нулём.
                '/' === $node->op && null !== $by => self::scale($left, 0.0 === $by ? 0.0 : 1 / $by),
                default => self::nonlinear([$left, $right]),
            };
        }
        if ($node instanceof FuncCallNode) {
            $args = array_map($this->node(...), $node->args);

            return 'SUM' === strtoupper($node->name) ? array_reduce($args, self::add(...), []) : self::nonlinear($args);
        }

        return [];
    }

    /** Число, записанное в формуле; null — выражение со статьями или переменными. */
    private static function number(Node $node): ?float
    {
        if ($node instanceof NumberNode) {
            return $node->value;
        }
        if ($node instanceof UnaryNode) {
            $value = self::number($node->expr);

            return null === $value ? null : -$value;
        }
        if (!$node instanceof BinaryNode) {
            return null;
        }
        $left = self::number($node->left);
        $right = self::number($node->right);

        return null === $left || null === $right ? null : match ($node->op) {
            '+' => $left + $right,
            '-' => $left - $right,
            '*' => $left * $right,
            '/' => 0.0 === $right ? 0.0 : $left / $right,
            default => null,
        };
    }

    /**
     * @param Parts $left
     * @param Parts $right
     *
     * @return Parts
     */
    private static function add(array $left, array $right): array
    {
        foreach ($right as $id => $factor) {
            $current = array_key_exists($id, $left) ? $left[$id] : 0.0;
            $left[$id] = null === $factor || null === $current ? null : $current + $factor;
        }

        return $left;
    }

    /**
     * @param Parts $parts
     *
     * @return Parts
     */
    private static function scale(array $parts, float $by): array
    {
        return array_map(static fn (?float $factor): ?float => null === $factor ? null : $factor * $by, $parts);
    }

    /**
     * @param array<Parts> $parts
     *
     * @return Parts
     */
    private static function nonlinear(array $parts): array
    {
        return array_map(static fn (?float $factor): ?float => null, array_reduce($parts, self::add(...), []));
    }
}
