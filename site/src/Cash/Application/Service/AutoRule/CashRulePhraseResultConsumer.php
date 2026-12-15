<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\AutoRule\RequestCashRulePhraseAction;
use App\Cash\Application\DTO\CashRulePhraseExample;
use App\Cash\Application\DTO\CashRulePhraseWindow;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Infrastructure\Query\CashTransactionAutoRuleCandidateQuery;
use App\ServiceGateway\Application\DTO\AiTaskResult;
use App\ServiceGateway\Enum\AiResultStatus;
use App\ServiceGateway\Facade\AiTaskResultConsumerInterface;
use Doctrine\DBAL\Connection;

final readonly class CashRulePhraseResultConsumer implements AiTaskResultConsumerInterface
{
    public function __construct(private Connection $db, private CashRulePhraseText $text, private CashTransactionAutoRuleCandidateQuery $history, private CashRulePhraseRefinement $refinement)
    {
    }

    public function supports(string $taskType): bool
    {
        return RequestCashRulePhraseAction::TASK === $taskType;
    }

    public function consume(AiTaskResult $result): void
    {
        $search = $this->db->fetchAssociative("SELECT counterparty_id, category_id, direction, training_from, checking_from, checking_to, is_exclusion, rule_id, rule_revision FROM cash_rule_phrase_search WHERE company_id = ? AND task_id = ? AND status IN ('sending', 'pending', 'retryable')", [$result->companyId, $result->taskId]);
        if (false === $search) {
            return;
        }
        $phrase = null;
        $status = 'failed';
        if (\in_array($result->status, [AiResultStatus::NEEDS_REVIEW, AiResultStatus::ACCEPTED], true)
            && 'cash_rule_phrase/v1' === $result->promptVersion && null !== $result->output && ['phrase'] === array_keys($result->output)) {
            $encoded = $result->output['phrase'];
            if (null === $encoded) {
                $status = 'insufficient';
            } elseif (\is_string($encoded)) {
                $phrase = $this->text->decode(
                    $encoded,
                    $result->companyId.'/'.$search['counterparty_id'].'/'.$search['category_id'],
                    $this->targetExamples($result->companyId, $search),
                    null === $search['training_from'] ? Operator::CONTAINS : Operator::ANY_PHRASE,
                );
                $status = null === $phrase ? 'failed' : 'ready';
            }
        }
        $this->db->executeStatement("UPDATE cash_rule_phrase_search SET status = ?, phrase = ? WHERE company_id = ? AND task_id = ? AND status IN ('sending', 'pending', 'retryable')", [$status, $phrase, $result->companyId, $result->taskId]);
    }

    /** @param array<string, mixed> $search
     * @return iterable<CashRulePhraseExample>
     */
    private function targetExamples(string $companyId, array $search): iterable
    {
        $window = CashRulePhraseWindow::fromRow($search);
        $corrections = null === $window || null === $search['rule_id'] ? null : $this->refinement->corrections(
            $companyId, (string) $search['rule_id'], (int) $search['rule_revision'], $window,
        );
        $history = $this->history->phraseHistory(
            $companyId, (string) $search['counterparty_id'], (string) $search['direction'],
            sampleForCategory: null === $window ? null : (string) $search['category_id'],
            from: $window?->trainingFrom, to: $window?->trainingTo(), correctedNegatives: $corrections,
        );
        foreach ($history as $row) {
            if (null === $window || ($row->categoryId === $search['category_id']) !== (bool) $search['is_exclusion']) {
                yield $row;
            }
        }
    }
}
