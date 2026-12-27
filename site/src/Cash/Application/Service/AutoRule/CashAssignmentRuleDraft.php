<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Domain\Policy\CashAutoRuleText;
use App\Cash\Domain\Policy\CashPurposeKey;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType as OperationType;
use App\Cash\Infrastructure\Query\CashAssignmentBatchStore;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Counterparty;

/**
 * Черновик правила из подтверждённого назначения: только признаки, общие для всех операций пакета.
 * ID правила — ID пакета, поэтому из одного назначения выходит не больше одного правила.
 *
 * @phpstan-type Example array{id: string, occurred_at: string, description: string|null, category_name: string|null, matches: bool}
 * @phpstan-type Source array{id: string, category_name: string, count: int, examples: list<Example>}
 */
final readonly class CashAssignmentRuleDraft
{
    private const int EXAMPLES = 5;
    /** Сколько последних операций контрагента проверить черновиком. */
    private const int CHECKED = 200;

    public function __construct(
        private CashAssignmentBatchStore $batches,
        private CashTransactionRepository $transactions,
        private CashAutoRuleMatcher $matcher,
    ) {
    }

    /** Назначение действует; null — у пользователя нет такого пакета. */
    public function isApplied(string $companyId, string $actorId, string $id): ?bool
    {
        $batch = $this->batches->find($companyId, $actorId, $id);

        return null === $batch ? null : null !== $batch['confirmed_at'] && null === $batch['undone_at'];
    }

    /**
     * @param list<CashflowCategory> $categories статьи, доступные в форме правила
     *
     * @return Source|null null — назначения нет, оно чужое, не подтверждено или отменено
     */
    public function fill(CashTransactionAutoRule $rule, string $actorId, string $batchId, array $categories): ?array
    {
        $companyId = (string) $rule->getCompany()->getId();
        $batch = $this->batches->find($companyId, $actorId, $batchId);
        if (null === $batch || null === $batch['confirmed_at'] || null !== $batch['undone_at']) {
            return null;
        }
        $rows = array_values($this->transactions->findForAssignment(array_keys($this->batches->items($companyId, $batchId, true)), $companyId));
        if ([] === $rows) {
            return null;
        }
        // Включает правило человек, после проверки.
        $rule->setMode(CashTransactionAutoRuleMode::DISABLED);
        $directions = array_unique(array_map(static fn (CashTransaction $tx): string => $tx->getDirection()->value, $rows));
        $rule->setOperationType(match (true) {
            \count($directions) > 1 => OperationType::ANY,
            CashDirection::INFLOW === $rows[0]->getDirection() => OperationType::INFLOW,
            default => OperationType::OUTFLOW,
        });
        $category = array_find($categories, static fn (CashflowCategory $item): bool => $item->getId() === $batch['category_id']);
        if (null !== $category) {
            $rule->setCashflowCategory($category);
        }
        $party = self::commonCounterparty($rows);
        $rule->setName(mb_substr(implode(' → ', array_filter([$party?->getName(), $category?->getName()])), 0, 255));
        if (null !== $party) {
            $rule->addCondition(new CashTransactionAutoRuleCondition(field: Field::COUNTERPARTY, operator: Operator::EQUAL, counterparty: $party));
        }
        $words = self::commonWords($rows, $party?->getName());
        if ('' !== $words) {
            $rule->addCondition(new CashTransactionAutoRuleCondition(field: Field::DESCRIPTION, operator: Operator::ALL_WORDS, value: $words));
        } elseif (null === $party) {
            // Общих признаков нет: пустое условие форма не сохранит, пока его не заполнят.
            $rule->addCondition(new CashTransactionAutoRuleCondition(field: Field::DESCRIPTION, operator: Operator::CONTAINS));
        }

        return ['id' => $batchId, 'category_name' => $batch['category_name'], 'count' => \count($rows), 'examples' => $this->examples($rule, $rows, $party, $batch['category_id'])];
    }

    /**
     * Операции того же контрагента вне статьи пакета, первыми — те, что правило взяло бы: видно, не слишком ли широко условие.
     *
     * @param non-empty-list<CashTransaction> $rows
     *
     * @return list<Example>
     */
    private function examples(CashTransactionAutoRule $rule, array $rows, ?Counterparty $party, string $categoryId): array
    {
        if (null === $party || OperationType::ANY === $rule->getOperationType()) {
            return [];
        }

        $examples = array_map(fn (CashTransaction $tx): array => [
            'id' => (string) $tx->getId(),
            'occurred_at' => $tx->getOccurredAt()->format('Y-m-d'),
            'description' => $tx->getDescription(),
            'category_name' => $tx->getSingleSplitCategory()?->getName(),
            'matches' => $this->matcher->matches($rule, $tx),
        ], $this->transactions->findOutsideCategory((string) $rule->getCompany()->getId(), (string) $party->getId(), $rows[0]->getDirection(), $categoryId, self::CHECKED));
        usort($examples, static fn (array $a, array $b): int => $b['matches'] <=> $a['matches']);

        return \array_slice($examples, 0, self::EXAMPLES);
    }

    /** @param non-empty-list<CashTransaction> $rows */
    private static function commonCounterparty(array $rows): ?Counterparty
    {
        $first = $rows[0]->getCounterparty();

        return array_all($rows, static fn (CashTransaction $tx): bool => $tx->getCounterparty()?->getId() === $first?->getId()) ? $first : null;
    }

    /**
     * Слова, которые есть в назначении каждой операции, без реквизитов платежа и имени контрагента.
     *
     * @param non-empty-list<CashTransaction> $rows
     */
    private static function commonWords(array $rows, ?string $partyName): string
    {
        $common = null;
        foreach ($rows as $tx) {
            $words = explode(' ', CashPurposeKey::of($tx->getDescription()) ?? '');
            $common = null === $common ? $words : array_intersect($common, $words);
        }
        $party = explode(' ', CashAutoRuleText::normalize($partyName));
        $result = '';
        foreach (array_unique($common) as $word) {
            // Значение условия — до 255 символов.
            // Общий номер — это договор: без него правило взяло бы и платежи по другим договорам контрагента.
            if (1 === preg_match('/\pN|^\pL{3,}$/u', $word) && !\in_array($word, $party, true) && mb_strlen($result.' '.$word) <= 255) {
                $result = trim($result.' '.$word);
            }
        }

        return $result;
    }
}
