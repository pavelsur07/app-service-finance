<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Cash\Application\AutoRule\EnqueueCashAutoRulesAction;
use App\Cash\Application\AutoRule\PreviewCashAutoRuleRunAction;
use App\Cash\Application\DTO\CashAutoRuleRunFilter;
use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Application\Service\AutoRule\CashAutoRuleConflictRecorder;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use App\Cash\Message\ApplyCashAutoRuleRunItem;
use App\Cash\Message\EnqueueCashAutoRuleRun;
use App\Cash\MessageHandler\ApplyAutoRulesForTransactionHandler;
use App\Cash\MessageHandler\EnqueueCashAutoRuleRunHandler;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class CashAutoRuleRunTest extends PostgresResetTestCase
{
    public function testAllocationAutoRuleRunSkipsOnlyGroupPair(): void
    {
        $owner = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'HOSTKEY'));
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withAmount('1990.00');
        $from = new \DateTimeImmutable('2026-01-01');
        $to = new \DateTimeImmutable('2026-01-31');
        $shown = $builder->withId(Uuid::uuid7()->toString())->withOccurredAt($from)->withDirection(CashDirection::OUTFLOW)->build()->setDescription('HOSTKEY');
        $companyId = (string) $company->getId();
        $project = new \App\Company\Entity\ProjectDirection(Uuid::uuid7()->toString(), $company, 'Группа');
        $center = new \App\Company\Entity\FinancialResponsibilityCenter($companyId, 'SALE', 'Продажи');
        $rule->setProjectDirection($project)->setResponsibilityCenterId($center->getId());
        $child = (new \App\Company\Entity\ProjectDirection(Uuid::uuid7()->toString(), $company, 'Дочерний'))->setParent($project);
        foreach ([$owner, $company, $account, $category, $project, $center, $rule, $shown, $child, new \App\Company\Entity\FinancialResponsibilityCenterProject($companyId, $project, $center)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $run = self::getContainer()->get(PreviewCashAutoRuleRunAction::class)($company, (string) $owner->getId(), new CashAutoRuleRunFilter($from, $to, CashTransactionAutoRuleApplyMode::SAFE));
        $store = self::getContainer()->get(CashAutoRuleRunStore::class);
        self::assertSame(1, $store->reasons($companyId, $run)['unavailable'] ?? 0);
        self::assertSame(['OUTFLOW' => '1990.00'], array_column($store->totals($companyId, $run), 'amount', 'direction'));
    }

    public function testConfirmedRunUsesOnlyShownTransactionsAndSkipsChangedPlans(): void
    {
        $owner = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'HOSTKEY'));
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withAmount('1990.00');
        $from = new \DateTimeImmutable('2026-01-01');
        $to = new \DateTimeImmutable('2026-01-31');
        $shown = $builder->withId(Uuid::uuid7()->toString())->withOccurredAt($from)->withDirection(CashDirection::OUTFLOW)->build()->setDescription('HOSTKEY');
        $changed = $builder->withId(Uuid::uuid7()->toString())->withOccurredAt($to)->withDirection(CashDirection::INFLOW)->build()->setDescription('Возврат HOSTKEY');
        $outside = $builder->withId(Uuid::uuid7()->toString())->withOccurredAt($to->modify('+1 day'))->build()->setDescription('HOSTKEY');
        foreach ([$owner, $company, $account, $category, $rule, $shown, $changed, $outside] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $companyId = (string) $company->getId();
        $actorId = (string) $owner->getId();
        $categoryId = $category->getId();
        $transport = $this->pipeline();
        $transport->reset();
        $rival = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Другое правило', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $rival->setPriority($rule->getPriority() - 1);
        $rival->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'HOSTKEY'));
        $this->em->persist($rival);
        $this->em->flush();
        $selected = new CashAutoRuleRunFilter($from, $to, CashTransactionAutoRuleApplyMode::SAFE, [(string) $account->getId()], [(string) $rival->getId()]);
        $preview = self::getContainer()->get(PreviewCashAutoRuleRunAction::class);
        $foreign = CompanyBuilder::aCompany()->withIndex(2)->withOwner($owner)->build();
        $foreignAccount = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($foreign)->build();
        $foreignCategory = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($foreign)->build();
        $foreignRule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $foreign, 'Чужое правило', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $foreignCategory);
        foreach ([$foreign, $foreignAccount, $foreignCategory, $foreignRule] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        foreach ([[[(string) $foreignAccount->getId()], []], [[], [(string) $foreignRule->getId()]]] as [$accounts, $rules]) {
            try {
                $preview($company, $actorId, new CashAutoRuleRunFilter($from, $to, CashTransactionAutoRuleApplyMode::SAFE, $accounts, $rules));
                self::fail('Счета и правила вне компании не могут быть выбраны.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('вашей компании', $error->getMessage());
            }
        }
        $selectedId = $preview($company, $actorId, $selected);
        $store = self::getContainer()->get(CashAutoRuleRunStore::class);
        self::assertSame([], $store->totals($companyId, $selectedId));
        self::assertSame(['other_winner' => 2], $store->reasons($companyId, $selectedId));

        $filter = new CashAutoRuleRunFilter($from, $to, CashTransactionAutoRuleApplyMode::SAFE, [(string) $account->getId()]);
        $preview = self::getContainer()->get(PreviewCashAutoRuleRunAction::class);
        $run = $preview($company, $actorId, $filter);
        $store = self::getContainer()->get(CashAutoRuleRunStore::class);
        self::assertSame(['INFLOW' => '1990.00', 'OUTFLOW' => '1990.00'], array_column($store->totals($companyId, $run), 'amount', 'direction'));
        self::assertSame([], $transport->getSent());
        self::assertNull($shown->getCashflowCategory());

        $late = $builder->withId(Uuid::uuid7()->toString())->withOccurredAt($from)->build()->setDescription('HOSTKEY');
        $this->em->persist($late);
        $changed->setDescription('Исправленное описание');
        $this->em->flush();
        $transport->reset();
        $enqueue = self::getContainer()->get(EnqueueCashAutoRulesAction::class);
        $foreign = Uuid::uuid7()->toString();
        self::assertNull($store->find($foreign, $run));
        try {
            $enqueue->confirm($companyId, $foreign, $run, false);
            self::fail('Запуск должен принадлежать финансисту, создавшему предпросмотр.');
        } catch (\App\Cash\Exception\CashAutoRuleRunException) {
            self::assertSame([], $transport->getSent());
        }
        $unavailable = $this->createStub(\Symfony\Component\Messenger\MessageBusInterface::class);
        $unavailable->method('dispatch')->willThrowException(new \Symfony\Component\Messenger\Exception\TransportException('queue unavailable'));
        try {
            (new EnqueueCashAutoRulesAction($unavailable, $this->connection, $store))->confirm($companyId, $actorId, $run, false);
            self::fail('Сбой отправки должен прервать подтверждение.');
        } catch (\Symfony\Component\Messenger\Exception\TransportException) {
            self::assertNull($store->find($companyId, $run)['confirmed_at'] ?? null);
        }
        $enqueue->confirm($companyId, $actorId, $run, false);
        $enqueue->confirm($companyId, $actorId, $run, false);
        $messages = array_map(static fn (\Symfony\Component\Messenger\Envelope $envelope): object => $envelope->getMessage(), $this->pipeline()->getSent());
        self::assertNotEmpty($messages);
        $transport->reset();
        foreach ($messages as $message) {
            self::assertInstanceOf(EnqueueCashAutoRuleRun::class, $message);
            self::getContainer()->get(EnqueueCashAutoRuleRunHandler::class)($message);
        }
        $ids = [];
        $worker = self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class);
        foreach ($transport->getSent() as $envelope) {
            $item = $envelope->getMessage();
            self::assertInstanceOf(ApplyCashAutoRuleRunItem::class, $item);
            $ids[$item->transactionId] = true;
            $worker->applyRunItem($item);
            $worker->applyRunItem($item);
        }
        self::assertCount(2, $ids);
        self::assertSame(['applied' => 1, 'stale' => 1], $store->counts($companyId, $run));
        self::assertSame($categoryId, $this->em->find(CashTransaction::class, $shown->getId())?->getCashflowCategory()?->getId());
        foreach ([$changed, $outside, $late] as $transaction) {
            self::assertNull($this->em->find(CashTransaction::class, $transaction->getId())?->getCashflowCategory());
        }
    }

    public function testReplacementPreviewDistinguishesRulesAndAiAndRequiresConfirmation(): void
    {
        $owner = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $builder = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company);
        $old = $builder->withIndex(1)->build();
        $new = $builder->withIndex(2)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Услуги хостинга', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $new);
        foreach ([$owner, $company, $account, $old, $new, $rule] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $companyId = (string) $company->getId();
        $actorId = (string) $owner->getId();
        $date = new \DateTimeImmutable('2026-02-01');
        $transactions = [];
        foreach (['autoRules' => 'RUB', 'aiSuggestion' => 'USD', 'manual' => 'EUR', 'manual_after_preview' => 'RUB'] as $source => $currency) {
            $auditSource = 'manual_after_preview' === $source ? 'autoRules' : $source;
            $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)
                ->withId(Uuid::uuid7()->toString())->withOccurredAt($date)->withCashflowCategory($old)->build()->setCurrency($currency);
            $transactions[$source] = $tx;
            $this->em->persist($tx);
            $this->em->persist(new \App\Shared\Entity\AuditLog(
                $companyId,
                CashTransaction::class,
                (string) $tx->getId(),
                \App\Shared\Enum\AuditLogAction::UPDATE,
                [$auditSource => ['cashflowCategory' => ['id' => $rule->getId(), 'revision' => 1]], 'changes' => ['cashflowCategory' => ['before' => null, 'after' => $old->getId()]]],
                createdAt: new \DateTimeImmutable('-1 minute'),
            ));
        }
        $this->em->flush();
        foreach (['autoRules', 'aiSuggestion', 'manual_after_preview'] as $source) {
            $split = $transactions[$source]->getSplits()->first();
            self::assertInstanceOf(\App\Cash\Entity\Transaction\CashTransactionSplit::class, $split);
            $split->changeSource(\App\Cash\Enum\Transaction\CashTransactionSplitSource::AUTO);
        }
        $this->em->flush();
        $preview = self::getContainer()->get(PreviewCashAutoRuleRunAction::class);
        $store = self::getContainer()->get(CashAutoRuleRunStore::class);
        $safe = $preview($company, $actorId, new CashAutoRuleRunFilter($date, $date, CashTransactionAutoRuleApplyMode::SAFE));
        self::assertSame(['protected' => 4], $store->reasons($companyId, $safe));
        $replace = $preview($company, $actorId, new CashAutoRuleRunFilter($date, $date, CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED));
        self::assertSame(['protected' => 1, 'replace_ai' => 1, 'replace_rule' => 2], $store->reasons($companyId, $replace));
        self::assertSame(['RUB', 'USD'], array_column($store->totals($companyId, $replace), 'currency'));
        $byReason = array_column($store->totalsByReason($companyId, $replace), null, 'reason');
        self::assertSame('USD', $byReason['replace_ai']['currency']);
        self::assertSame('RUB', $byReason['replace_rule']['currency']);
        self::assertSame('EUR', $byReason['protected']['currency']);
        self::assertSame('2000.00', $byReason['replace_rule']['amount']);

        $enqueue = self::getContainer()->get(EnqueueCashAutoRulesAction::class);
        try {
            $enqueue->confirm($companyId, $actorId, $replace, false);
            self::fail('Режим замены должен быть подтверждён отдельно.');
        } catch (\App\Cash\Exception\CashAutoRuleRunException) {
            self::assertNull($store->find($companyId, $replace)['confirmed_at'] ?? null);
        }

        $manual = $transactions['manual_after_preview'];
        self::assertSame('auto', $this->connection->fetchOne('SELECT source FROM cash_transaction_split WHERE cash_transaction_id = ?', [$manual->getId()]));
        $row = new \App\Cash\Application\DTO\CashTransactionSplitInput();
        $row->amount = $manual->getAmount();
        $row->cashflowCategoryId = $old->getId();
        $split = new \App\Cash\Application\DTO\CashTransactionSplitsInput();
        $split->rows = [$row];
        self::getContainer()->get(\App\Cash\Application\Transaction\SaveCashTransactionSplitsAction::class)($manual, $split);
        $aiId = (string) $transactions['aiSuggestion']->getId();
        $this->em->persist(new \App\Cash\Entity\Review\CashCategoryReviewItem(
            $companyId, $aiId, \App\Cash\Enum\Review\CashCategoryReviewItemKind::SAMPLE, [],
            \App\Cash\Enum\Review\CashCategorySource::AI_AUTO, $old->getId(), $old->getId(), false,
            $actorId, new \DateTimeImmutable('+2 minutes'),
        ));
        $this->em->flush();
        $fresh = $preview($company, $actorId, new CashAutoRuleRunFilter($date, $date, CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED));
        self::assertSame(['protected' => 3, 'replace_rule' => 1], $store->reasons($companyId, $fresh));

        $transport = $this->pipeline();
        $transport->reset();
        $enqueue->confirm($companyId, $actorId, $replace, true);
        $enqueueMessage = $transport->getSent()[0]->getMessage();
        self::assertInstanceOf(EnqueueCashAutoRuleRun::class, $enqueueMessage);
        $transport->reset();
        self::getContainer()->get(EnqueueCashAutoRuleRunHandler::class)($enqueueMessage);
        $worker = self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class);
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(ApplyCashAutoRuleRunItem::class, $message);
            $worker->applyRunItem($message);
        }
        self::assertSame(['applied' => 1, 'no_change' => 1, 'stale' => 2], $store->counts($companyId, $replace));
        self::assertSame($old->getId(), $this->em->find(CashTransaction::class, $aiId)?->getCashflowCategory()?->getId());
        self::assertSame($new->getId(), $this->em->find(CashTransaction::class, $transactions['autoRules']->getId())?->getCashflowCategory()?->getId());
    }

    public function testExhaustedMessengerRetriesBecomeVisibleInRunResult(): void
    {
        $owner = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $this->em->persist($owner);
        $this->em->persist($company);
        $this->em->flush();
        $companyId = (string) $company->getId();
        $actorId = (string) $owner->getId();
        $id = Uuid::uuid7()->toString();
        $txId = Uuid::uuid7()->toString();
        $store = self::getContainer()->get(CashAutoRuleRunStore::class);
        $date = new \DateTimeImmutable('2026-03-01');
        $store->create($companyId, $id, $actorId, new CashAutoRuleRunFilter($date, $date, CashTransactionAutoRuleApplyMode::SAFE));
        $store->addItems($companyId, $id, [[
            'transaction_id' => $txId, 'occurred_at' => '2026-03-01', 'currency' => 'RUB',
            'direction' => 'OUTFLOW', 'amount' => '1990.00', 'fingerprint' => str_repeat('f', 64), 'details' => [],
        ]]);
        self::getContainer()->get(EnqueueCashAutoRulesAction::class)->confirm($companyId, $actorId, $id, false);
        $subscriber = self::getContainer()->get(\App\Cash\EventSubscriber\CashAutoRuleRunFailureSubscriber::class);
        $exception = new \RuntimeException('test failure');
        $item = new \Symfony\Component\Messenger\Envelope(new ApplyCashAutoRuleRunItem($companyId, $id, $txId));
        $retry = new \Symfony\Component\Messenger\Event\WorkerMessageFailedEvent($item, 'async_pipeline', $exception);
        $retry->setForRetry();
        $subscriber->onMessageFailed($retry);
        self::assertSame(['pending' => 1], $store->counts($companyId, $id));
        $run = new \Symfony\Component\Messenger\Envelope(new EnqueueCashAutoRuleRun($companyId, $id));
        $subscriber->onMessageFailed(new \Symfony\Component\Messenger\Event\WorkerMessageFailedEvent($run, 'async_pipeline', $exception));
        self::assertTrue($store->find($companyId, $id)['dispatch_failed'] ?? false);
        $subscriber->onMessageFailed(new \Symfony\Component\Messenger\Event\WorkerMessageFailedEvent($item, 'async_pipeline', $exception));
        self::assertSame(['failed' => 1], $store->counts($companyId, $id));
    }

    public function testConfirmedPartialApplicationRecordsObservedCategoryConflict(): void
    {
        $owner = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $builder = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company);
        $first = $builder->withIndex(1)->build();
        $second = $builder->withIndex(2)->build();
        $party = \App\Tests\Builders\Company\CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $left = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Первое', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $first, $party);
        $right = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Второе', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $second);
        $date = new \DateTimeImmutable('2026-03-01');
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withOccurredAt($date)->build();
        foreach ([$owner, $company, $account, $first, $second, $party, $left, $right, $tx] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $id = (string) $tx->getId();
        $companyId = (string) $company->getId();
        $actorId = (string) $owner->getId();

        $preview = self::getContainer()->get(PreviewCashAutoRuleRunAction::class);
        $run = $preview($company, $actorId, new CashAutoRuleRunFilter($date, $date, CashTransactionAutoRuleApplyMode::SAFE));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cash_auto_rule_category_conflict WHERE company_id = ?', [$companyId]));
        self::getContainer()->get(EnqueueCashAutoRulesAction::class)->confirm($companyId, $actorId, $run, false);
        $worker = self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class);
        $worker->applyRunItem(new ApplyCashAutoRuleRunItem($companyId, $run, $id));
        $worker->applyRunItem(new ApplyCashAutoRuleRunItem($companyId, $run, $id));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cash_auto_rule_category_conflict WHERE company_id = ? AND transaction_id = ?', [$companyId, $id]));
        $evaluation = $this->connection->fetchAllAssociative(
            'SELECT matched_rules, no_category_match, category_conflict FROM cash_auto_rule_evaluation WHERE company_id = ? AND transaction_id = ?',
            [$companyId, $id],
        );
        self::assertCount(1, $evaluation);
        self::assertFalse((bool) $evaluation[0]['no_category_match']);
        self::assertTrue((bool) $evaluation[0]['category_conflict']);
        $matches = json_decode((string) $evaluation[0]['matched_rules'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey($left->getId().':1', $matches);
        self::assertArrayHasKey($right->getId().':1', $matches);
        $applied = $this->em->find(CashTransaction::class, $id);
        self::assertInstanceOf(CashTransaction::class, $applied);
        self::assertSame($party->getId(), $applied->getCounterparty()?->getId());
        self::assertNull($applied->getCashflowCategory());

        $recorder = self::getContainer()->get(CashAutoRuleConflictRecorder::class);
        $this->connection->transactional(static function () use ($recorder, $applied): void {
            $recorder->record($applied, new CashTransactionAutoRuleMatchResult(null));
        });
        $sameDay = $this->connection->fetchAllAssociative(
            'SELECT no_category_match, category_conflict FROM cash_auto_rule_evaluation WHERE company_id = ? AND transaction_id = ?',
            [$companyId, $id],
        );
        self::assertCount(1, $sameDay);
        self::assertTrue((bool) $sameDay[0]['no_category_match']);
        self::assertTrue((bool) $sameDay[0]['category_conflict']);
    }

    public function testConfirmedRunWaitsForClosingPeriodAndSkipsTheItemOnRetry(): void
    {
        $owner = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'HOSTKEY'));
        $date = new \DateTimeImmutable('2026-03-01');
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withOccurredAt($date)->build()->setDescription('HOSTKEY');
        foreach ([$owner, $company, $account, $category, $rule, $tx] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $companyId = (string) $company->getId();
        $actorId = (string) $owner->getId();
        $run = self::getContainer()->get(PreviewCashAutoRuleRunAction::class)($company, $actorId, new CashAutoRuleRunFilter($date, $date, CashTransactionAutoRuleApplyMode::SAFE));
        self::getContainer()->get(EnqueueCashAutoRulesAction::class)->confirm($companyId, $actorId, $run, false);

        $closing = \Doctrine\DBAL\DriverManager::getConnection($this->connection->getParams());
        $closing->beginTransaction();
        $this->connection->executeStatement("SET lock_timeout = '250ms'");
        try {
            $closing->executeStatement("UPDATE companies SET finance_lock_before = '2026-03-02' WHERE id = ?", [$companyId]);
            $message = new ApplyCashAutoRuleRunItem($companyId, $run, (string) $tx->getId());
            $worker = self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class);
            try {
                $worker->applyRunItem($message);
                self::fail('Подтверждённый запуск должен ожидать закрытие периода.');
            } catch (\Doctrine\DBAL\Exception\DriverException $exception) {
                self::assertSame('55P03', $exception->getSQLState());
            }
            $store = self::getContainer()->get(CashAutoRuleRunStore::class);
            self::assertSame(['pending' => 1], $store->counts($companyId, $run));
            $closing->commit();

            // Воркеры Messenger сбрасывают Doctrine между доставками.
            self::ensureKernelShutdown();
            self::bootKernel();
            $this->em = self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
            $worker = self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class);
            $worker->applyRunItem($message);
            self::assertSame(['stale' => 1], self::getContainer()->get(CashAutoRuleRunStore::class)->counts($companyId, $run));
            self::assertNull($this->em->getConnection()->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$tx->getId()]));
        } finally {
            $this->connection->executeStatement('SET lock_timeout = 0');
            $closing->close();
        }
    }

    private function pipeline(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async_pipeline');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
