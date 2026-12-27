<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Finance\Engine\DependencyExtractor;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Formula\BinaryNode;
use App\Finance\Formula\FuncCallNode;
use App\Finance\Formula\Node;
use App\Finance\Formula\Parser;
use App\Finance\Formula\Tokenizer;
use App\Finance\Formula\TokenType;
use App\Finance\Formula\UnaryNode;
use App\Finance\Report\PlFormulaVariables;

final readonly class PLAudit
{
    public function __construct(
        private Tokenizer $tokenizer = new Tokenizer(),
        private Parser $parser = new Parser(),
        private DependencyExtractor $dependencies = new DependencyExtractor(),
        private PLCategoryNameSimilarity $similarity = new PLCategoryNameSimilarity(),
    ) {
    }

    /**
     * @param PLCategory[] $tree дерево в порядке обхода
     *
     * @return array{paths: array<string,string>, inputs: array<string,list<string>>, issues: list<array{kind:string, ids:list<string>, message:string,source:string,severity:string}>}
     */
    public function inspect(array $tree, bool $duplicates = true): array
    {
        $byId = $inputs = [];
        foreach ($tree as $row) {
            $byId[(string) $row->getId()] = $row;
            $inputs[(string) $row->getId()] = [];
        }
        $paths = $codes = $issues = $names = [];
        foreach ($tree as $row) {
            $id = (string) $row->getId();
            $parent = $byId[(string) $row->getParent()?->getId()] ?? null;
            $parts = [$row->getName()];
            for ($p = $parent; null !== $p && count($parts) < PLCategory::MAX_LEVEL; $p = $p->getParent()) {
                array_unshift($parts, $p->getName());
            }
            $paths[$id] = implode(' / ', $parts);

            if (null !== $parent && $parent->getType()->sumsChildren($parent->getFormula())) {
                $inputs[(string) $parent->getId()][] = $id;
            }
            if ($row->getCode()) {
                $code = strtoupper($row->getCode());
                if (isset($codes[$code]) || PlFormulaVariables::isVariable($code)) {
                    $issues[] = ['kind' => 'code', 'ids' => [$id], 'message' => "Код $code занят или зарезервирован. Проверьте ссылки."];
                }
                $codes[$code] = $id;
            }
            if ($duplicates) {
                foreach ($names as $other => $name) {
                    if ($this->similarity->similar($name, $row->getName())) {
                        $issues[] = ['kind' => 'duplicate', 'ids' => [$other, $id], 'message' => 'Похожие названия. Сравните назначение и операции.'];
                        break;
                    }
                }
                $names[$id] = $row->getName();
            }
        }
        foreach ($tree as $row) {
            if (PLCategoryType::LEAF_INPUT === $row->getType() || $row->getType()->sumsChildren($row->getFormula())) {
                continue;
            }
            $id = (string) $row->getId();
            try {
                $tokens = $this->tokenizer->tokenize((string) $row->getFormula());
                foreach ($tokens as $token) {
                    if (TokenType::NUMBER === $token->type && !is_numeric($token->lexeme)) {
                        throw new \InvalidArgumentException();
                    }
                }
                $node = $this->parser->parse($tokens);
                $this->validateFunctions($node);
                foreach ($this->dependencies->extract($node) as $ref) {
                    $code = strtoupper($ref);
                    if (PlFormulaVariables::isVariable($code)) {
                        continue;
                    }
                    if (!isset($codes[$code])) {
                        $issues[] = ['kind' => 'unknown', 'ids' => [$id], 'message' => "Не найден код $code. Проверьте формулу."];
                        continue;
                    }
                    $inputs[$id][] = $codes[$code];
                }
            } catch (\InvalidArgumentException) {
                $issues[] = ['kind' => 'syntax', 'ids' => [$id], 'message' => 'Проверьте синтаксис формулы, имена функций и число аргументов.'];
            }
        }

        $visited = $stack = [];
        $visit = static function (string $id) use (&$visit, &$visited, &$stack, &$issues, $inputs): void {
            if (isset($stack[$id])) {
                $issues[] = ['kind' => 'cycle', 'ids' => array_slice(array_keys($stack), $stack[$id]), 'message' => 'Замкнутая цепочка расчёта. Уберите обратную ссылку.'];

                return;
            }
            if (isset($visited[$id])) {
                return;
            }
            $visited[$id] = true;
            $stack[$id] = count($stack);
            foreach ($inputs[$id] as $input) {
                $visit($input);
            }
            unset($stack[$id]);
        };
        foreach (array_keys($inputs) as $id) {
            $visit($id);
        }
        foreach ($tree as $row) {
            $parent = $byId[(string) $row->getParent()?->getId()] ?? null;
            $id = (string) $row->getId();
            if (null !== $parent && !in_array($id, $inputs[(string) $parent->getId()] ?? [], true)) {
                $issues[] = ['kind' => 'parent', 'ids' => [$id, (string) $parent->getId()], 'message' => 'Родитель не включает эту строку напрямую. Проверьте косвенные ссылки и назначение строки.'];
            }
        }

        foreach ($tree as $row) {
            $id = (string) $row->getId();
            if (PLCategoryType::LEAF_INPUT === $row->getType()) {
                $name = mb_strtolower($row->getName());
                if (('INCOME' === $row->getFlow()->value && preg_match('/^(аренда|расходы|зарплата|себестоимость)\b/u', $name))
                    || ('EXPENSE' === $row->getFlow()->value && preg_match('/^(выручка|доходы)\b/u', $name))) {
                    $issues[] = ['kind' => 'flow', 'ids' => [$id], 'message' => 'Название и движение могут расходиться. Проверьте направление и возвраты.'];
                }
            }
            foreach ($inputs[$id] as $input) {
                $overlap = array_intersect($inputs[$id], $inputs[$input]);
                if ([] !== $overlap) {
                    $issues[] = ['kind' => 'overlap', 'ids' => [$id, $input, reset($overlap)], 'message' => 'В итог входит строка и один из её компонентов. Сверьте знаки и исключите двойной учёт.'];
                    break;
                }
            }
        }
        foreach ($issues as $i => $issue) {
            $issues[$i]['severity'] = match ($issue['kind']) {
                'parent' => 'info',
                'duplicate','flow','overlap' => 'review',
                default => 'error',
            };
            $issues[$i]['source'] = in_array($issue['kind'], ['duplicate', 'flow', 'overlap'], true) ? 'rule' : 'system';
        }

        return compact('paths', 'inputs', 'issues');
    }

    private function validateFunctions(Node $node): void
    {
        if ($node instanceof FuncCallNode) {
            $valid = match (strtoupper($node->name)) {
                'SUM' => [] !== $node->args,
                'IF' => 3 === count($node->args),
                'SAFE_DIV' => 2 === count($node->args),
                default => false,
            };
            if (!$valid) {
                throw new \InvalidArgumentException();
            }
            foreach ($node->args as $arg) {
                $this->validateFunctions($arg);
            }
        } elseif ($node instanceof BinaryNode) {
            $this->validateFunctions($node->left);
            $this->validateFunctions($node->right);
        } elseif ($node instanceof UnaryNode) {
            $this->validateFunctions($node->expr);
        }
    }
}
