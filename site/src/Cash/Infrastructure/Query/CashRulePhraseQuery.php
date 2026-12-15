<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\DTO\CashRuleCandidateEvidence;
use App\Cash\Application\DTO\CashRulePhraseExample;
use App\Cash\Application\DTO\CashRulePhraseReview;
use App\Cash\Application\DTO\CashRulePhraseTarget;
use App\Cash\Application\DTO\CashRulePhraseWindow;
use App\Cash\Application\DTO\CashTransactionAutoRuleCandidate;
use App\Cash\Application\Service\AutoRule\CashRulePhraseRefinement;
use App\Cash\Domain\Policy\CashAutoRuleText;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use Doctrine\DBAL\Connection;

/** @phpstan-import-type PhraseMatches from CashRulePhraseReview */
final readonly class CashRulePhraseQuery
{
    private const SEARCHES = <<<'SQL'
        SELECT search.task_id, search.counterparty_id, party.name AS counterparty_name, search.direction,
               search.category_id, category.name AS category_name,
               CASE WHEN search.status IN ('pending', 'sending') AND search.requested_at < CURRENT_TIMESTAMP - INTERVAL '1 hour'
                    THEN 'delayed' ELSE search.status END AS status, search.phrase, search.training_from, search.checking_from, search.checking_to, search.is_exclusion, search.rule_id, search.rule_revision
        FROM cash_rule_phrase_search search
        JOIN counterparty party ON party.id = search.counterparty_id AND party.company_id = search.company_id AND NOT party.is_archived
        JOIN cashflow_categories category ON category.id = search.category_id AND category.company_id = search.company_id AND category.status = 'active'
             AND category.is_system = false AND NOT EXISTS (
                 SELECT 1 FROM cashflow_categories child WHERE child.company_id = search.company_id AND child.parent_id = category.id
             )
        WHERE search.company_id = :company
        SQL;

    public function __construct(private Connection $db, private CashTransactionAutoRuleCandidateQuery $history, private CashRulePhraseRefinement $refinement)
    {
    }

    /** @return list<CashRulePhraseTarget> */
    public function searches(string $companyId): array
    {
        $rows = $this->db->fetchAllAssociative(self::SEARCHES.' ORDER BY requested_at DESC, task_id LIMIT 30', ['company' => $companyId]);

        return array_map(CashRulePhraseTarget::fromRow(...), $rows);
    }

    public function review(string $companyId, string $taskId): ?CashRulePhraseReview
    {
        $search = $this->db->fetchAssociative(self::SEARCHES.' AND task_id = :task', ['company' => $companyId, 'task' => $taskId]);
        if (false === $search || 'ready' !== $search['status'] || !\is_string($search['phrase'])) {
            return null;
        }
        $window = CashRulePhraseWindow::fromRow($search);
        $category = (string) $search['category_id'];
        $phrase = $search['phrase'];
        $exclusion = (bool) $search['is_exclusion'];
        $party = (string) $search['counterparty_id'];
        $direction = (string) $search['direction'];
        $history = $this->history->phraseHistory($companyId, $party, $direction, from: $window?->checkingFrom, to: $window?->checkingTo, includeBlank: $exclusion);
        $matches = $this->measure($history, $category, $phrase, $window, $exclusion);
        $training = null === $window ? $matches : $this->measure(
            $this->history->phraseHistory($companyId, $party, $direction, from: $window->trainingFrom, to: $window->trainingTo(), includeBlank: $exclusion),
            $category, $phrase, $window, $exclusion,
        );
        $priorFrom = null === $window ? null : (new \DateTimeImmutable($window->checkingFrom))
            ->modify('-'.CashTransactionAutoRuleCandidateQuery::PERIOD_DAYS.' days')->format('Y-m-d');
        $prior = null === $window ? null : $this->measure(
            $this->history->phraseHistory($companyId, $party, $direction, from: $priorFrom, to: $window->trainingTo(), includeBlank: $exclusion),
            $category, $phrase, $window, $exclusion,
        );
        $evidence = null === $window ? null : new CashRuleCandidateEvidence(
            $exclusion ? 'Исключение по фразе из других статей' : 'Фраза из назначений целевой статьи',
            $window->trainingFrom, $window->checkingFrom, $window->checkingTo,
            $matches['target'] + $matches['other'], $matches['other'],
            array_map(static fn (CashRulePhraseExample $op): array => ['id' => $op->id, 'date' => $op->occurredAt, 'category' => $op->categoryName], $matches['examples']['other']),
            $matches['otherByCategory'],
        );
        $ruleId = $search['rule_id'];
        $ruleRevision = isset($search['rule_revision']) ? (int) $search['rule_revision'] : null;
        $canEdit = null === $ruleId || null !== $this->refinement->resolve($companyId, $ruleId, $ruleRevision);
        $candidate = null;
        if ($canEdit && $training['target'] >= 2 && (!$exclusion || $training['excludedOther'] >= 2)) {
            $candidate = new CashTransactionAutoRuleCandidate(
                Field::COUNTERPARTY, $party, (string) $search['counterparty_name'],
                CashTransactionAutoRuleOperationType::from($direction), $category, (string) $search['category_name'],
                $training['target'], 0,
                phrase: null === $window ? $phrase : null,
                conditions: null === $window ? [] : CashRulePhraseTarget::ruleConditions($phrase, $exclusion),
                evidence: $evidence,
                sourceRuleId: $ruleId,
                sourceRuleRevision: $ruleRevision,
            );
        }

        return new CashRulePhraseReview($candidate, $matches, $prior, $priorFrom, $evidence, $exclusion, !$canEdit);
    }

    /**
     * @param iterable<CashRulePhraseExample> $history
     *
     * @return PhraseMatches
     */
    private function measure(iterable $history, string $category, string $phrase, ?CashRulePhraseWindow $window, bool $exclusion): array
    {
        $otherByCategory = [];
        $counts = ['target' => 0, 'other' => 0, 'excludedTarget' => 0, 'excludedOther' => 0];
        $examples = ['target' => [], 'other' => [], 'excludedTarget' => [], 'excludedOther' => []];
        foreach ($history as $operation) {
            $operator = null === $window ? Operator::CONTAINS : Operator::ANY_PHRASE;
            $phraseMatches = CashAutoRuleText::matches($operation->description, $operator, $phrase);
            if (!$exclusion && !$phraseMatches) {
                continue;
            }
            $target = $operation->categoryId === $category;
            $group = $exclusion && $phraseMatches ? ($target ? 'excludedTarget' : 'excludedOther') : ($target ? 'target' : 'other');
            ++$counts[$group];
            if ('other' === $group) {
                $otherByCategory[$operation->categoryName] = ($otherByCategory[$operation->categoryName] ?? 0) + 1;
            }
            if (\count($examples[$group]) < 5) {
                $examples[$group][] = $operation;
            }
        }

        return $counts + ['examples' => $examples, 'otherByCategory' => $otherByCategory];
    }
}
