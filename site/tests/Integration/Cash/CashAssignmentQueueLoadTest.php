<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash;

use App\Cash\Api\Request\CashAssignmentQueueRequest;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Facade\CashFacade;
use App\Cash\Infrastructure\Query\CashAssignmentQueueQuery;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

final class CashAssignmentQueueLoadTest extends IntegrationTestCase
{
    public function testTenThousandOpenRowsStayWithinLimits(): void
    {
        $statement = ControlStatement::seed($this->em, self::getContainer()->get(CashFacade::class), 9851);
        $company = $statement->company;
        $db = $this->em->getConnection();
        $db->executeStatement(
            "INSERT INTO cash_transaction (id, company_id, money_account_id, direction, amount, currency, occurred_at, booked_at, description, is_transfer, raw_data, allocated_amount, created_at, updated_at, has_violated_document, imported_description_overridden)
             SELECT gen_random_uuid(), ?, ?, 'OUTFLOW', 10, 'RUB', CURRENT_DATE, CURRENT_DATE, 'Оплата по договору поставки ' || n || repeat(' текст назначения', 6), false, '{}', 0, now(), now(), false, false FROM generate_series(1, 10000) n",
            [$company->getId(), $statement->account->getId()],
        );
        $db->executeStatement(
            "INSERT INTO cash_category_suggestion (id, company_id, transaction_id, task_id, requested_at, status, category_id, confidence, verdict) SELECT gen_random_uuid(), company_id, id, gen_random_uuid(), now(), 'suggested', ?, 0.9, 'accepted' FROM cash_transaction WHERE company_id = ?",
            [$statement->categories['ads']->getId(), $company->getId()],
        );
        // Только что вставленные строки без статистики дают случайный план; на живой базе её ведёт autovacuum.
        $db->executeStatement('ANALYZE cash_transaction, cash_category_suggestion');
        gc_collect_cycles();
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $started = microtime(true);

        $page = self::getContainer()->get(CashAssignmentQueueQuery::class)->page($company, [], new CashAssignmentQueueRequest(), 1, 50);

        $seconds = microtime(true) - $started;
        $megabytes = (memory_get_peak_usage() - $memory) / 1048576;
        self::assertSame(10000, $page['summary']['open_count']);
        self::assertLessThan(5.0, $seconds);
        self::assertLessThan(96.0, $megabytes);
    }

    /** Худший случай для групп и правил: один контрагент, все назначения разные, каждую операцию проверяет правило. */
    public function testDifferentPurposesWithRuleStayWithinLimits(): void
    {
        $statement = ControlStatement::seed($this->em, self::getContainer()->get(CashFacade::class), 9852);
        $statement->import();
        $company = $statement->company;
        $party = $statement->operation('03')->getCounterparty();
        self::assertNotNull($party);
        $db = $this->em->getConnection();
        $db->executeStatement(
            "INSERT INTO cash_transaction (id, company_id, money_account_id, counterparty_id, direction, amount, currency, occurred_at, booked_at, description, is_transfer, raw_data, allocated_amount, created_at, updated_at, has_violated_document, imported_description_overridden)
             SELECT gen_random_uuid(), ?, ?, ?, 'OUTFLOW', 10, 'RUB', CURRENT_DATE, CURRENT_DATE, 'Оплата ' || translate(md5(n::text), '0123456789', 'ghijklmnop'), false, '{}', 0, now(), now(), false, false FROM generate_series(1, 10000) n",
            [$company->getId(), $statement->account->getId(), $party->getId()],
        );
        $rule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $company, 'Оплата', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $statement->categories['ads']);
        $rule->setMode(CashTransactionAutoRuleMode::SUGGEST);
        $rule->addCondition((new CashTransactionAutoRuleCondition(Uuid::uuid4()->toString(), $rule))
            ->setField(CashTransactionAutoRuleConditionField::DESCRIPTION)
            ->setOperator(CashTransactionAutoRuleConditionOperator::CONTAINS)->setValue('оплата'));
        $this->em->persist($rule);
        $this->em->flush();
        $db->executeStatement('ANALYZE cash_transaction');
        gc_collect_cycles();
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $started = microtime(true);

        $page = self::getContainer()->get(CashAssignmentQueueQuery::class)->page($company, [], new CashAssignmentQueueRequest(), 1, 50);

        $seconds = microtime(true) - $started;
        $megabytes = (memory_get_peak_usage() - $memory) / 1048576;
        self::assertGreaterThan(9000, $page['groups'][0]['subgroups_total']);
        self::assertCount(50, $page['groups'][0]['subgroups']);
        self::assertSame('rule', $page['groups'][0]['subgroups'][49]['suggestion']['source'] ?? null);
        self::assertLessThan(10.0, $seconds);
        self::assertLessThan(192.0, $megabytes);
    }
}
