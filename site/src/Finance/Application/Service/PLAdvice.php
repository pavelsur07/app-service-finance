<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLExpenseType;
use App\Finance\Enum\PLFlow;
use App\Finance\Enum\PLValueFormat;
use App\Finance\Formula\Tokenizer;
use App\Finance\Report\PlFormulaVariables;

final readonly class PLAdvice
{
    public function __construct(private PLAssistantTasks $tasks, private PLAudit $audit, private PLCategoryTreeExporter $exporter, private PLCategoryNameSimilarity $similarity)
    {
    }

    /**
     * @param list<PLCategory> $tree
     *
     * @return array<string,mixed>
     */
    public function suggest(string $companyId, string $userId, array $tree, ?PLCategory $current, string $goal, string $title, string $instruction, bool $start): array
    {
        if (!in_array($goal, ['formula', null === $current ? 'create' : 'edit'], true) || '' === trim($title) || mb_strlen($title) > 255 || mb_strlen($instruction) > 600 || ('create' !== $goal && '' === trim($instruction))) {
            throw new \DomainException('Укажите название и опишите задачу.');
        }
        $paths = $this->audit->inspect($tree, false)['paths'];
        $rows = $similar = $codes = [];
        foreach ($tree as $row) {
            $id = (string) $row->getId();
            if ($row !== $current && $this->similarity->similar($title, $row->getName())) {
                $similar[] = $id;
            }
            if (null !== $row->getCode()) {
                $codes[] = strtoupper($row->getCode());
            }
            if (count($rows) < 150) {
                $rows[] = ['path' => mb_substr($paths[$id], 0, 512), 'code' => $row->getCode(), 'kind' => $row->getType()->value, 'flow' => $row->getFlow()->value];
            }
        }
        $revision = hash('sha256', serialize([$current?->getId(), $this->exporter->fromEntities($tree)]));
        $response = $this->tasks->lookup($companyId, $userId, PLAssistantTasks::ADVICE, $revision, compact('goal', 'title', 'instruction', 'rows'), $start);
        $base = ['state' => $response['state'], 'paths' => (object) $paths, 'partial' => count($tree) > count($rows)];
        if ('ready' !== $response['state']) {
            return $base + ['similar' => $similar];
        }
        $answer = $response['output'] ?? [];
        $reason = $answer['reason'] ?? '';
        $question = $answer['question'] ?? '';
        if (!is_string($reason) || '' === trim($reason) || !is_string($question)) {
            throw new \DomainException('Ответ помощника не прошёл проверку.');
        }
        $index = $answer['duplicate'] ?? null;
        if (is_int($index) && isset($rows[$index]) && $tree[$index] !== $current) {
            $similar[] = (string) $tree[$index]->getId();
        }
        if ('' !== $question) {
            return $base + ['similar' => array_values(array_unique($similar)), 'reason' => $reason, 'question' => $question, 'fields' => (object) []];
        }
        $fields = [];
        $options = ['type' => PLCategoryType::class, 'expenseType' => PLExpenseType::class, 'format' => PLValueFormat::class, 'flow' => PLFlow::class];
        foreach ($options as $key => $enum) {
            $value = $answer['expenseType' === $key ? 'expense_type' : $key] ?? null;
            if (is_string($value) && null !== $enum::tryFrom($value) && ('flow' !== $key || 'create' === $goal) && ('formula' !== $goal || 'format' === $key)) {
                $fields[$key] = $value;
            }
        }
        if ('formula' === $goal) {
            $formula = $answer['formula'] ?? null;
            if (is_string($formula) && '' !== trim($formula) && !str_contains($formula, '/') && mb_strlen($formula) <= 512) {
                $fields['formula'] = $formula;
            } else {
                throw new \DomainException('Формула не прошла проверку. Для деления используйте SAFE_DIV.');
            }
        } else {
            $name = $answer['name'] ?? null;
            if (is_string($name) && '' !== trim($name) && mb_strlen($name) <= 255) {
                $fields['name'] = $name;
            }
            $parent = $answer['parent'] ?? null;
            if (is_int($parent) && isset($rows[$parent]) && $tree[$parent]->getType()->sumsChildren($tree[$parent]->getFormula())) {
                $parentId = (string) $tree[$parent]->getId();
                try {
                    new PLDraftTree($tree[$parent]->getCompany(), $tree, $current, $parentId);
                    $fields['parent'] = $parentId;
                } catch (\DomainException) {
                    // Предложенная ветка недоступна, остальные поля проверяем независимо.
                }
            }
            $code = $answer['code'] ?? null;
            if ('create' === $goal && is_string($code) && strlen($code) <= 64 && preg_match('/^'.Tokenizer::IDENT_PATTERN.'$/D', $code) && !PlFormulaVariables::isVariable($code) && !in_array(strtoupper($code), $codes, true)) {
                $fields['code'] = strtoupper($code);
            }
        }

        return $base + ['similar' => array_values(array_unique($similar)), 'reason' => $reason, 'question' => $question, 'fields' => (object) $fields];
    }
}
