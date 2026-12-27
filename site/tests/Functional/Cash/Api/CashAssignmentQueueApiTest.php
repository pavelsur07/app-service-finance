<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Facade\CashFacade;
use App\Finance\Entity\Document;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class CashAssignmentQueueApiTest extends WebTestCaseBase
{
    public function testControlStatementSummaryAndGroups(): void
    {
        $client = static::createClient();
        $statement = $this->statement(9601);
        $body = $this->get($client, $statement, ['importId' => $statement->importId]);

        self::assertSame(['source_rows' => 10, 'created' => 9, 'matched' => 0, 'duplicates' => 1, 'errors' => 0, 'skipped' => 0, 'deleted_later' => 0],
            array_intersect_key($body['import'], array_flip(['source_rows', 'created', 'matched', 'duplicates', 'errors', 'skipped', 'deleted_later'])));
        $statuses = array_column($body['summary']['statuses'], null, 'status');
        self::assertSame([3, 3, 3, 6], [$statuses['assigned']['count'], $statuses['suggested']['count'], $statuses['unassigned']['count'], $body['summary']['open_count']]);
        $open = ['INFLOW' => '0.00', 'OUTFLOW' => '0.00'];
        foreach (['suggested', 'unassigned'] as $status) {
            foreach ($statuses[$status]['totals'] as $total) {
                $open[$total['direction']] = bcadd($open[$total['direction']], $total['amount'], 2);
            }
        }
        self::assertSame(['INFLOW' => '500.00', 'OUTFLOW' => '62000.00'], $open);

        $groups = array_values(array_filter($body['groups'], static fn (array $group): bool => 'Яндекс' === $group['counterparty']['name']));
        self::assertCount(1, $groups);
        self::assertSame([3, '28000.00', 2], [$groups[0]['count'], $groups[0]['amount'], count($groups[0]['subgroups'])]);
        self::assertSame([[2, '25000.00'], [1, '3000.00']], array_map(static fn (array $part): array => [$part['count'], $part['amount']], $groups[0]['subgroups']));

        $rows = $this->get($client, $statement, ['group' => $groups[0]['subgroups'][0]['key']])['rows'];
        self::assertEqualsCanonicalizing([$statement->id('03'), $statement->id('04')], array_column($rows, 'id'));
        self::assertSame(['ai', 'Реклама'], [$rows[0]['suggestions'][0]['source'], $rows[0]['suggestions'][0]['category_name']]);
        // Проценты и возврат комиссии — один контрагент, но разные группы.
        self::assertCount(2, array_filter($body['groups'], static fn (array $group): bool => 'Банк' === $group['counterparty']['name']));
    }

    public function testTotalsUseTheWholeSelectionAndCurrenciesStayApart(): void
    {
        $client = static::createClient();
        $statement = $this->statement(9602);
        $this->em()->getConnection()->executeStatement("UPDATE cash_transaction SET currency = 'USD' WHERE id = ?", [$statement->id('08')]);
        $page = $this->get($client, $statement, ['view' => 'rows', 'limit' => '1']);

        self::assertCount(1, $page['rows']);
        self::assertSame(6, $page['total']);
        $unassigned = array_column($page['summary']['statuses'], null, 'status')['unassigned'];
        self::assertSame([
            ['currency' => 'RUB', 'direction' => 'OUTFLOW', 'count' => 2, 'amount' => '34000.00'],
            ['currency' => 'USD', 'direction' => 'INFLOW', 'count' => 1, 'amount' => '500.00'],
        ], $unassigned['totals']);
    }

    public function testClosedPeriodAndIncompletePartsAreSeparated(): void
    {
        $client = static::createClient();
        $statement = $this->statement(9603);
        $rest = new CashflowCategory(Uuid::uuid4()->toString(), $statement->company);
        $rest->setName('Нераспределено')->setSystemCode(CashflowCategory::SYSTEM_UNALLOCATED);
        $this->em()->persist($rest);
        $tx = $statement->operation('09');
        $tx->setCashflowCategory(null);
        $tx->replaceSplits([
            new CashTransactionSplit($tx, $statement->categories['rent'], '20000.00', CashTransactionSplitSource::MANUAL),
            new CashTransactionSplit($tx, $rest, '10000.00', CashTransactionSplitSource::MANUAL),
        ]);
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement('UPDATE cash_transaction SET occurred_at = CURRENT_DATE - 1 WHERE id = ?', [$statement->id('07')]);
        // Равная границе дата доступна, предыдущая — закрыта.
        $this->em()->getConnection()->executeStatement('UPDATE companies SET finance_lock_before = CURRENT_DATE WHERE id = ?', [$statement->company->getId()]);
        $this->em()->clear();

        $body = $this->get($client, $statement, ['tab' => 'unavailable', 'view' => 'rows']);

        $rows = array_column($body['rows'], null, 'id');
        self::assertCount(2, $rows);
        self::assertSame(['locked', '4000.00'], [$rows[$statement->id('07')]['status'], $rows[$statement->id('07')]['open_amount']]);
        self::assertSame(['parts', '10000.00'], [$rows[$statement->id('09')]['status'], $rows[$statement->id('09')]['open_amount']]);
        self::assertSame(date('Y-m-d'), $body['summary']['open_from']);
        $total = '0.00';
        foreach ($body['summary']['statuses'] as $status) {
            foreach ($status['totals'] as $part) {
                $total = bcadd($total, 'INFLOW' === $part['direction'] ? $part['amount'] : '-'.$part['amount'], 2);
            }
        }
        self::assertSame('138000.00', $total, 'Статусы вместе дают весь оборот выборки.');
    }

    public function testUnavailableRowsFormTheirOwnSubgroup(): void
    {
        $client = static::createClient();
        $statement = $this->statement(9608);
        $db = $this->em()->getConnection();
        $db->executeStatement('DELETE FROM cash_category_suggestion WHERE company_id = ?', [$statement->company->getId()]);
        $db->executeStatement('UPDATE cash_transaction SET occurred_at = CURRENT_DATE - 1 WHERE id = ?', [$statement->id('03')]);
        $db->executeStatement('UPDATE companies SET finance_lock_before = CURRENT_DATE WHERE id = ?', [$statement->company->getId()]);
        $tx = $statement->operation('05');
        $this->em()->persist((new Document(Uuid::uuid4()->toString(), $tx->getCompany()))->setDate($tx->getOccurredAt())->setCashTransaction($tx));
        $this->em()->flush();
        $this->em()->clear();

        $rows = array_column($this->get($client, $statement, ['view' => 'rows'])['rows'], null, 'id');
        [$closed, $open, $documented] = [$rows[$statement->id('03')], $rows[$statement->id('04')], $rows[$statement->id('05')]];
        self::assertSame(['locked', 'unassigned', 'document'], [$closed['status'], $open['status'], $documented['status']]);
        self::assertNotSame($closed['group'], $open['group'], 'Выбор группы целиком не читает закрытые строки.');
        foreach ($this->get($client, $statement, [])['groups'] as $group) {
            foreach ($group['subgroups'] as $part) {
                self::assertContains($part['selectable'], [0, $part['count']]);
            }
        }
        self::assertSame(2, $this->get($client, $statement, ['tab' => 'unavailable', 'view' => 'rows'])['total']);
    }

    public function testGroupKeyBelongsToOneCompany(): void
    {
        $client = static::createClient();
        $keys = [];
        foreach ([9609, 9610] as $index) {
            $statement = $this->statement($index);
            // Без контрагента, назначения и предложения ключ зависел бы только от направления и валюты.
            $this->em()->getConnection()->executeStatement('UPDATE cash_transaction SET counterparty_id = NULL WHERE company_id = ?', [$statement->company->getId()]);
            $this->em()->getConnection()->executeStatement('DELETE FROM cash_category_suggestion WHERE company_id = ?', [$statement->company->getId()]);
            $keys[] = array_column($this->get($client, $statement, ['view' => 'rows'])['rows'], 'group');
        }

        self::assertNotSame([], $keys[0]);
        self::assertSame([], array_intersect(...$keys));
    }

    public function testRuleSuggestionJoinsTheQueueAndDisagreementNeedsAChoice(): void
    {
        $client = static::createClient();
        $statement = $this->statement(9607);
        $rule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $statement->company, 'Облако', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $statement->categories['cloud']);
        $rule->setMode(CashTransactionAutoRuleMode::SUGGEST);
        $rule->addCondition((new CashTransactionAutoRuleCondition(Uuid::uuid4()->toString(), $rule))
            ->setField(CashTransactionAutoRuleConditionField::DESCRIPTION)
            ->setOperator(CashTransactionAutoRuleConditionOperator::CONTAINS)->setValue('облачный'));
        $this->em()->persist($rule);
        $this->em()->flush();

        $body = $this->get($client, $statement, ['tab' => 'choice', 'view' => 'rows']);

        $row = array_column($body['rows'], null, 'id')[$statement->id('05')];
        self::assertTrue($row['conflict']);
        self::assertSame(['rule', 'ai'], array_column($row['suggestions'], 'source'));
        self::assertSame(1, $body['summary']['conflicts']);
        self::assertSame(2, $this->get($client, $statement, ['tab' => 'suggested', 'view' => 'rows'])['total']);
    }

    public function testAnotherCompanyImportIsNeitherShownNorCounted(): void
    {
        $client = static::createClient();
        $foreign = $this->statement(9604);
        $mine = $this->statement(9605);

        $body = $this->get($client, $mine, ['importId' => $foreign->importId]);

        self::assertNull($body['import']);
        self::assertSame([0, []], [$body['summary']['open_count'], $body['groups']]);
    }

    public function testReadingDoesNotChangeOperations(): void
    {
        $client = static::createClient();
        $statement = $this->statement(9606);
        $sql = 'SELECT md5(string_agg(t::text, \'|\' ORDER BY id)) FROM cash_transaction t WHERE company_id = ?';
        $before = $this->em()->getConnection()->fetchOne($sql, [$statement->company->getId()]);
        for ($i = 0; $i < 5; ++$i) {
            $this->get($client, $statement, []);
        }
        self::assertSame($before, $this->em()->getConnection()->fetchOne($sql, [$statement->company->getId()]));
    }

    private function statement(int $index): ControlStatement
    {
        $statement = ControlStatement::seed($this->em(), static::getContainer()->get(CashFacade::class), $index);
        self::assertSame([9, 1, 0], $statement->import());
        $statement->classify();

        return $statement;
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    private function get(KernelBrowser $client, ControlStatement $statement, array $query): array
    {
        $client->loginUser($statement->owner);
        $this->setClientSessionValue($client, 'active_company_id', $statement->company->getId());
        $client->request('GET', '/api/cash/assignment-queue', $query);
        self::assertResponseIsSuccessful((string) $client->getResponse()->getContent());

        return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
