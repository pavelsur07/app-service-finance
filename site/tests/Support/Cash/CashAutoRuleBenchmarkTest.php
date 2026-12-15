<?php

declare(strict_types=1);

namespace App\Tests\Support\Cash;

use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\AutoRule\CashAutoRuleApplicationPlanner;
use App\Cash\Application\Service\AutoRule\CashAutoRuleMatcher;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleComparisonVersion as Version;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType as Direction;
use App\Cash\Infrastructure\Doctrine\CashAutoRuleCommitBarrier;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\Message\EnqueueAutoRulesForRange;
use App\Cash\MessageHandler\ApplyAutoRulesForTransactionHandler;
use App\Cash\MessageHandler\EnqueueAutoRulesForRangeHandler;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/** Explicitly run this fixture against the dedicated local benchmark database. */
final class CashAutoRuleBenchmarkTest extends PostgresResetTestCase
{
    private const SIZE = 5000;

    protected function resetDb(): void
    {
        if ('cash_rules_benchmark' !== $this->connection->fetchOne('SELECT current_database()')) {
            throw new \LogicException('The benchmark requires the dedicated cash_rules_benchmark database.');
        }

        parent::resetDb();
    }

    public function testSyntheticWorkload(): void
    {
        $matcher = self::getContainer()->get(CashAutoRuleMatcher::class);
        $planner = self::getContainer()->get(CashAutoRuleApplicationPlanner::class);
        $actors = [];
        $micro = [];
        foreach ([Version::LEGACY, Version::NORMALIZED] as $variant => $version) {
            $owner = UserBuilder::aUser()->withIndex($variant + 500)->build();
            $company = CompanyBuilder::aCompany()->withIndex($variant + 500)->withOwner($owner)->build();
            $actors[(string) $company->getId()] = (string) $owner->getId();
            $categories = [];
            $accounts = [];
            $rules = [];
            $this->em->persist($owner);
            $this->em->persist($company);
            for ($i = 0; $i < 2; ++$i) {
                $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex($variant * 2 + $i + 500)->withCompany($company)->withName('Category '.$i)->build();
                $account = MoneyAccountBuilder::aMoneyAccount()->withId(self::identifier("account/$variant/$i"))->withName("Account $i")->forCompany($company)->build();
                $categories[] = $category;
                $accounts[] = $account;
                $this->em->persist($category);
                $this->em->persist($account);
            }
            for ($i = 0; $i < 100; ++$i) {
                $rule = new CashTransactionAutoRule(self::identifier("rule/$variant/$i"), $company, "Rule $i", CashTransactionAutoRuleAction::FILL, Direction::ANY, $categories[$i % 2]);
                $rule->setComparisonVersion($version);
                $condition = new CashTransactionAutoRuleCondition(
                    field: Field::DESCRIPTION, operator: Operator::CONTAINS, value: sprintf('SHOP%02d', $i),
                );
                $rule->addCondition($condition);
                $rules[] = $rule;
            }
            $times = [];
            $date = new \DateTimeImmutable('2026-01-01');
            memory_reset_peak_usage();
            $memory = memory_get_usage();
            for ($i = 0; $i < self::SIZE; ++$i) {
                $transaction = self::operation($variant, $i, $company, $accounts[$i % 2], $date, CashDirection::OUTFLOW);
                $start = hrtime(true);
                $result = $matcher->match($transaction, $rules);
                $plan = $planner->create($result, $transaction, []);
                $times[] = (hrtime(true) - $start) / 1e6;
                self::assertSame($rules[$i % 100]->getId(), $result->rule?->getId());
                self::assertSame($categories[$i % 2]->getId(), $plan->changes['cashflowCategory']['after'] ?? null);
            }
            $micro[$version->value] = self::timings($times) + ['peak_extra_bytes' => memory_get_peak_usage() - $memory];

            $project = new ProjectDirection(self::identifier("project/$variant"), $company, 'Hosting');
            $center = new FinancialResponsibilityCenter((string) $company->getId(), 'CFO_HOSTING', 'Hosting');
            (new \ReflectionProperty(FinancialResponsibilityCenter::class, 'id'))->setValue($center, self::identifier("center/$variant"));
            $pair = new FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center);
            $counterparty = CounterpartyBuilder::aCounterparty()
                ->withId(self::identifier("counterparty/$variant"))
                ->withCompany($company)
                ->build();
            $unallocated = new CashflowCategory(self::identifier("unallocated/$variant"), $company);
            $unallocated->setName('Не распределено');
            $unallocated->markAsSystem(CashflowCategory::CODE_UNALLOCATED);
            foreach ([$project, $center, $pair, $counterparty, $unallocated] as $entity) {
                $this->em->persist($entity);
            }
            // The database workload mixes directions, exact fields, and conflicts.
            foreach ($rules as $i => $rule) {
                if (0 === $i % 3) {
                    $rule->setProjectDirection($project)->setResponsibilityCenterId($center->getId());
                }
                if (0 === $i % 5) {
                    $rule->setCounterparty($counterparty);
                }
                if ($i < 50) {
                    $rule->setOperationType(Direction::OUTFLOW);
                } elseif ($i < 75) {
                    $rule->setOperationType(Direction::INFLOW);
                }
                if (0 === $i % 3) {
                    $rule->addCondition(new CashTransactionAutoRuleCondition(
                        field: Field::MONEY_ACCOUNT, operator: Operator::EQUAL, moneyAccount: $accounts[$i % 2],
                    ));
                }
                if ($i >= 96) {
                    $condition = $rule->getConditions()->first();
                    self::assertInstanceOf(CashTransactionAutoRuleCondition::class, $condition);
                    $condition->setValue(sprintf('SHOP%02d', $i - 95));
                    $rule->setCashflowCategory($categories[1 - ($i - 95) % 2]);
                    $rule->setOperationType(Direction::OUTFLOW);
                }
                $this->em->persist($rule);
            }
            $this->em->flush();
            $this->seedOperations($variant, $company, $accounts, $date);
        }

        /** @var DebugDataHolder $queries */
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        $queued = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$queued): Envelope {
            self::assertInstanceOf(ApplyAutoRulesForTransaction::class, $message);
            $queued[] = $message;

            return new Envelope($message);
        });
        $arguments = [$bus, self::getContainer()->get(CashTransactionRepository::class), $this->em, new NullLogger()];
        // The same benchmark also runs in the baseline checkout.
        if (class_exists(CashAutoRuleCommitBarrier::class)) {
            $arguments[] = new CashAutoRuleCommitBarrier($bus);
        }
        $range = (new \ReflectionClass(EnqueueAutoRulesForRangeHandler::class))->newInstanceArgs($arguments);
        $enqueueStats = [];
        foreach ($actors as $companyId => $actorId) {
            $queries->reset();
            memory_reset_peak_usage();
            $memory = memory_get_usage();
            $start = hrtime(true);
            $range(new EnqueueAutoRulesForRange($companyId, correlationId: self::identifier('range/'.$companyId), initiatedByUserId: $actorId));
            $enqueueStats[] = [
                'ms' => round((hrtime(true) - $start) / 1e6, 2),
                'peak_extra_bytes' => memory_get_peak_usage() - $memory,
                'sql' => count($queries->getData()['default'] ?? []),
            ];
        }
        self::assertCount(2 * self::SIZE, $queued);
        self::assertCount(2 * self::SIZE, array_unique(array_column($queued, 'transactionId')));
        $sample = [];
        foreach (array_chunk($queued, self::SIZE) as $companyMessages) {
            usort($companyMessages, static fn (ApplyAutoRulesForTransaction $a, ApplyAutoRulesForTransaction $b): int => $a->transactionId <=> $b->transactionId);
            array_push($sample, ...array_slice($companyMessages, 0, 500));
        }
        $apply = self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class);
        $first = $this->measureWorker($apply, $queries, $sample);
        $outcomes = $this->outcomes();
        $replay = $this->measureWorker($apply, $queries, array_slice($sample, 0, 100));
        self::assertSame($outcomes, $this->outcomes(), 'Repeat deliveries keep the same outcomes and assignment audit.');
        self::assertGreaterThan(0, $first['sql']);
        self::assertGreaterThan(0, $outcomes['audits']);
        self::assertGreaterThan(0, $outcomes['conflicts']);
        fwrite(\STDOUT, json_encode([
            'micro' => $micro, 'enqueued' => count($queued), 'range' => $enqueueStats, 'first' => $first, 'replay' => $replay, 'outcomes' => $outcomes,
        ], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT)."\n");
    }

    /** @param list<MoneyAccount> $accounts */
    private function seedOperations(int $variant, Company $company, array $accounts, \DateTimeImmutable $day): void
    {
        $companyId = (string) $company->getId();
        $accountIds = [(string) $accounts[0]->getId(), (string) $accounts[1]->getId()];
        $guard = self::getContainer()->get(AutoRuleDispatchGuard::class);
        $guard->suppress(function () use ($variant, $companyId, $accountIds, $day): void {
            for ($offset = 0; $offset < self::SIZE; $offset += 250) {
                $company = $this->em->getReference(Company::class, $companyId);
                self::assertInstanceOf(Company::class, $company);
                $accounts = array_map(function (string $id): MoneyAccount {
                    $account = $this->em->getReference(MoneyAccount::class, $id);
                    self::assertInstanceOf(MoneyAccount::class, $account);

                    return $account;
                }, $accountIds);
                for ($i = $offset; $i < $offset + 250; ++$i) {
                    $date = 0 === $variant ? $day : $day->modify('+'.($i % 365).' days');
                    $direction = 0 === $i % 4 ? CashDirection::INFLOW : CashDirection::OUTFLOW;
                    $this->em->persist(self::operation($variant, $i, $company, $accounts[$i % 2], $date, $direction));
                }
                $this->em->flush();
                $this->em->clear();
            }
        });
    }

    private static function operation(int $variant, int $i, Company $company, MoneyAccount $account, \DateTimeImmutable $date, CashDirection $direction): CashTransaction
    {
        return (new CashTransaction(self::identifier("operation/$variant/$i"), $company, $account, $direction, '1990.00', 'RUB', $date))
            ->setDescription(sprintf('Оплата услуг SHOP%02d за период, платёж %05d', $i % 100, $i));
    }

    private static function identifier(string $value): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'cash-rules-benchmark/'.$value)->toString();
    }

    /** @param list<ApplyAutoRulesForTransaction> $messages
     * @return array{attempts: int, total_ms: float, p95_ms: float, sql: int, for_update_query_p95_ms: float, peak_extra_bytes: int}
     */
    private function measureWorker(ApplyAutoRulesForTransactionHandler $apply, DebugDataHolder $queries, array $messages): array
    {
        $times = $locks = [];
        $count = 0;
        $queries->reset();
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        foreach ($messages as $message) {
            $start = hrtime(true);
            $apply($message);
            $times[] = (hrtime(true) - $start) / 1e6;
            foreach ($queries->getData()['default'] ?? [] as $query) {
                ++$count;
                if (str_contains($query['sql'], 'FOR UPDATE')) {
                    $locks[] = (float) $query['executionMS'] * 1000;
                }
            }
            $queries->reset();
        }

        return self::timings($times) + [
            'attempts' => count($messages), 'sql' => $count, 'for_update_query_p95_ms' => self::timings($locks)['p95_ms'],
            'peak_extra_bytes' => memory_get_peak_usage() - $memory,
        ];
    }

    /** @return array{sha256: string, audits: int, conflicts: int} */
    private function outcomes(): array
    {
        $data = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT tx.id, tx.amount, tx.currency, tx.direction, tx.cashflow_category_id, tx.project_direction_id,
                   tx.responsibility_center_id, tx.counterparty_id, ev.matched_rules, ev.category_conflict,
                   ev.no_category_match, audit.assignments, conflicts.rules, splits.items
            FROM cash_transaction tx
            LEFT JOIN (
                SELECT DISTINCT ON (company_id, transaction_id) company_id, transaction_id, matched_rules, category_conflict, no_category_match
                FROM cash_auto_rule_evaluation
                ORDER BY company_id, transaction_id, observed_on DESC
            ) ev ON ev.transaction_id = tx.id AND ev.company_id = tx.company_id
            LEFT JOIN (
                SELECT a.company_id, a.entity_id,
                       jsonb_agg(jsonb_build_array(a.actor_user_id, a.diff::jsonb -> 'correlationId', a.diff::jsonb -> 'mode',
                                                   a.diff::jsonb -> 'autoRules', a.diff::jsonb -> 'changes') ORDER BY a.created_at) AS assignments
                FROM audit_log a
                WHERE a.diff::jsonb -> 'autoRules' IS NOT NULL
                GROUP BY a.company_id, a.entity_id
            ) audit ON audit.company_id = tx.company_id AND audit.entity_id = tx.id::text
            LEFT JOIN (
                SELECT company_id, transaction_id, jsonb_agg(jsonb_build_array(rule_id, revision) ORDER BY rule_id, revision) AS rules
                FROM cash_auto_rule_category_conflict
                GROUP BY company_id, transaction_id
            ) conflicts ON conflicts.company_id = tx.company_id AND conflicts.transaction_id = tx.id
            LEFT JOIN (
                SELECT cash_transaction_id, jsonb_agg(jsonb_build_array(cashflow_category_id, amount, source) ORDER BY cashflow_category_id) AS items
                FROM cash_transaction_split
                GROUP BY cash_transaction_id
            ) splits ON splits.cash_transaction_id = tx.id
            ORDER BY tx.id
            SQL);
        self::assertCount(2 * self::SIZE, $data);
        foreach (['cashflow_category_id', 'project_direction_id', 'responsibility_center_id', 'counterparty_id'] as $field) {
            self::assertNotEmpty(array_filter(array_column($data, $field)), $field);
        }

        return [
            'sha256' => hash('sha256', json_encode($data, \JSON_THROW_ON_ERROR)),
            'audits' => count(array_filter($data, static fn (array $row): bool => null !== $row['assignments'])),
            'conflicts' => count(array_filter($data, static fn (array $row): bool => (bool) $row['category_conflict'])),
        ];
    }

    /** @param list<float> $times
     * @return array{total_ms: float, p95_ms: float}
     */
    private static function timings(array $times): array
    {
        sort($times, \SORT_NUMERIC);

        return ['total_ms' => round(array_sum($times), 2), 'p95_ms' => round($times[(int) ceil(count($times) * 0.95) - 1] ?? 0, 3)];
    }
}
