<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Application\Category\EnsureCashflowSystemCategoriesAction;
use App\Cash\Application\DTO\CreateCashTransferCommand;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Facade\CashFacade;
use App\Finance\Entity\Document;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Functional\Cash\Api\AutoRule\AutoRuleApiTestTrait;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Что назначение статьи не меняет и что очередь не смешивает (docs/tasks/cash-dds-statement-stabilization, Stage 4). */
final class CashAssignmentInvariantsTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    private const string BATCHES = '/api/cash/assignment-batches';

    private KernelBrowser $client;
    private ControlStatement $statement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->statement = ControlStatement::seed($this->em(), static::getContainer()->get(CashFacade::class), 9861);
        $this->statement->import();
        $this->statement->classify();
        $this->login($this->client, $this->statement->owner, $this->statement->company);
    }

    public function testAssignUndoAndAssignAgainChangeOnlyTheCategory(): void
    {
        $company = (string) $this->statement->company->getId();
        $this->surroundings($company);
        $before = $this->state($company);
        $splits = $this->splits($company);
        self::assertSame(12, (int) explode(':', $before['operations'])[0], '9 строк выписки, доллары и две стороны перевода.');

        $batch = $this->assign('ads', ['03', '04']);
        self::assertSame($before, $this->state($company));
        self::assertSame(2, \count(array_diff_assoc($this->splits($company), $splits)), 'Разбивка появилась ровно у двух операций.');

        $this->send($this->client, 'POST', self::BATCHES.'/'.$batch.'/undo');
        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->state($company));
        self::assertSame($splits, $this->splits($company));

        $this->assign('ads', ['03', '04']);
        $this->assign('bank', ['08']);
        self::assertSame($before, $this->state($company));
    }

    public function testTransferPartsAndDocumentStayOutOfThePackage(): void
    {
        $company = (string) $this->statement->company->getId();
        $this->surroundings($company);
        $tx = $this->statement->operation('05');
        $tx->replaceSplits(array_map(fn (string $code): CashTransactionSplit => new CashTransactionSplit($tx, $this->em()->getReference(CashflowCategory::class, (string) $this->statement->categories[$code]->getId()) ?? throw new \LogicException(), '1500.00', CashTransactionSplitSource::MANUAL), ['ads', 'cloud']));
        $this->em()->flush();
        /** @var list<string> $legs */
        $legs = $this->em()->getConnection()->fetchFirstColumn('SELECT id FROM cash_transaction WHERE company_id = ? AND is_transfer', [$company]);
        self::assertCount(2, $legs);
        $before = $this->splits($company);

        $plan = $this->send($this->client, 'POST', self::BATCHES, ['category_id' => (string) $this->statement->categories['ads']->getId(), 'ids' => [...$legs, $this->statement->id('05'), $this->statement->id('09')]]);

        self::assertResponseIsSuccessful();
        self::assertSame([], $plan['items']);
        self::assertEqualsCanonicalizing(['transfer', 'transfer', 'parts', 'document'], array_column($plan['excluded'], 'reason'));
        self::assertSame($before, $this->splits($company));
    }

    public function testHistoryNamesTheAuthorAndBothValues(): void
    {
        $id = $this->statement->id('03');
        $ads = (string) $this->statement->categories['ads']->getId();
        $batch = $this->assign('ads', ['03', '04']);
        $this->send($this->client, 'POST', self::BATCHES.'/'.$batch.'/undo');
        self::assertResponseIsSuccessful();

        $db = $this->em()->getConnection();
        $rows = $db->fetchAllAssociative("SELECT actor_user_id, diff::jsonb -> 'splits' AS splits, created_at FROM audit_log WHERE entity_id = ? AND (diff::jsonb -> 'splits') IS NOT NULL ORDER BY created_at", [$id]);
        self::assertCount(2, $rows);
        [$assigned, $undone] = array_map(static fn (array $row): array => json_decode((string) $row['splits'], true, 512, \JSON_THROW_ON_ERROR), $rows);
        self::assertSame([(string) $this->statement->owner->getId()], array_values(array_unique(array_column($rows, 'actor_user_id'))));
        self::assertSame([[], [$ads, 'manual']], [$assigned[0], [$assigned[1][0]['category'], $assigned[1][0]['source']]]);
        self::assertSame([$assigned[1], []], $undone);
        self::assertSame([$batch], $db->fetchFirstColumn('SELECT batch_id FROM cash_assignment_batch_item WHERE transaction_id = ? AND after_fingerprint IS NOT NULL', [$id]));
    }

    public function testDifferentPaymentsOfOneBankAreNotOneGroup(): void
    {
        $this->statement->import([
            ['fee', false, '100.00', 'Комиссия за обслуживание', '7728168971', 'Банк'],
            ['interest', false, '100.00', 'Проценты по кредиту', '7728168971', 'Банк'],
            ['principal', false, '100.00', 'Погашение основного долга по кредиту', '7728168971', 'Банк'],
            ['refund', true, '100.00', 'Возврат комиссии', '7728168971', 'Банк'],
            ['own', false, '100.00', 'Перевод собственных средств', '7728168971', 'Банк'],
        ]);

        self::assertCount(5, array_unique($this->groupKeys(['fee', 'interest', 'principal', 'refund', 'own'])));
    }

    public function testGroupKeepsPartiesCurrenciesDirectionsAndContractsApart(): void
    {
        $this->statement->import([
            ['a1', false, '100.00', 'Поставка по договору № 125, счёт 1', '7700000001', 'Ромашка'],
            ['a2', false, '100.00', 'Поставка по договору № 125, счёт 2', '7700000001', 'Ромашка'],
            ['contract', false, '100.00', 'Поставка по договору № 1250, счёт 3', '7700000001', 'Ромашка'],
            ['service', false, '100.00', 'Ремонт по договору № 125, счёт 4', '7700000001', 'Ромашка'],
            ['namesake', false, '100.00', 'Поставка по договору № 125, счёт 5', '7700000002', 'Ромашка'],
            ['inflow', true, '100.00', 'Поставка по договору № 125, счёт 6', '7700000001', 'Ромашка'],
            ['usd', false, '100.00', 'Поставка по договору № 125, счёт 7', '7700000001', 'Ромашка'],
            ['none1', false, '100.00', 'Поставка по договору № 125, счёт 8', '7700000003', 'Без имени'],
            ['none2', false, '100.00', 'Ремонт', '7700000003', 'Без имени'],
        ]);
        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE cash_transaction SET currency = 'USD' WHERE id = ?", [$this->statement->id('usd')]);
        $db->executeStatement('UPDATE cash_transaction SET counterparty_id = NULL WHERE id IN (?, ?)', [$this->statement->id('none1'), $this->statement->id('none2')]);

        $groups = $this->groupKeys(['a1', 'a2', 'contract', 'service', 'namesake', 'inflow', 'usd', 'none1']);
        self::assertSame($groups['a1'], $groups['a2'], 'Различается только номер счёта на оплату.');
        self::assertCount(7, array_unique($groups));
        // Без контрагента общего признака нет: строки вместе видны, но целиком не выбираются.
        $parts = array_merge(...array_column($this->getJson($this->client, '/api/cash/assignment-queue?limit=200')['groups'], 'subgroups'));
        self::assertFalse(array_column($parts, 'uniform', 'key')[$groups['none1']]);
    }

    /** Документ ОПиУ, возврат, перевод, сделка и валюта рядом с назначаемыми операциями. */
    private function surroundings(string $company): void
    {
        $em = $this->em();
        $facade = static::getContainer()->get(CashFacade::class);
        (static::getContainer()->get(EnsureCashflowSystemCategoriesAction::class))($company);
        $target = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid4()->toString())->withName('Второй счёт')->forCompany($this->statement->company)->withCurrency('RUB')->build();
        $em->persist($target);
        $tx = $this->statement->operation('09');
        $em->persist((new Document(Uuid::uuid4()->toString(), $tx->getCompany()))->setDate($tx->getOccurredAt())->setCashTransaction($tx));
        $em->flush();
        $em->wrapInTransaction(fn () => $facade->createTransfer(new CreateCashTransferCommand(
            $company, (string) $this->statement->account->getId(), (string) $target->getId(), '1000.00', '1000.00', new \DateTimeImmutable('today'), Uuid::uuid7()->toString(),
        )));
        $db = $em->getConnection();
        $db->executeStatement('INSERT INTO cash_refund (company_id, original_id, refund_id) VALUES (?, ?, ?)', [$company, $this->statement->id('06'), $this->statement->id('08')]);
        $deal = Uuid::uuid4()->toString();
        $db->executeStatement("INSERT INTO deals (id, company_id, number, type, channel, recognized_at, created_at, updated_at) VALUES (?, ?, 'D-1', 'sale', 'other', CURRENT_DATE, now(), now())", [$deal, $company]);
        $db->executeStatement('INSERT INTO deal_payments (id, company_id, deal_id, cash_id, actor_id, paid_at, gross, advance_vat, settlement_id, item_id) VALUES (gen_random_uuid(), ?, ?, ?, gen_random_uuid(), CURRENT_DATE, 100, 0, gen_random_uuid(), gen_random_uuid())', [$company, $deal, $this->statement->id('03')]);
        $this->statement->import([['usd', false, '70.00', 'Hosting', '7700000009', 'Hoster']]);
        $db->executeStatement("UPDATE cash_transaction SET currency = 'USD' WHERE id = ?", [$this->statement->id('usd')]);
        $em->clear();
    }

    /** @return array<string, mixed> */
    private function state(string $company): array
    {
        $state = [];
        foreach ([
            'operations' => 'SELECT id, occurred_at, booked_at, money_account_id, currency, amount, direction, description, counterparty_id, project_direction_id, responsibility_center_id, is_transfer, allocated_amount, deleted_at, import_log_id, external_id FROM cash_transaction WHERE company_id = :c',
            'documents' => 'SELECT id, cash_transaction_id, date, type, status FROM documents WHERE company_id = :c',
            'refunds' => 'SELECT original_id, refund_id FROM cash_refund WHERE company_id = :c',
            'deals' => 'SELECT id, deal_id, cash_id, gross FROM deal_payments WHERE company_id = :c',
            'balances' => 'SELECT money_account_id, date, opening_balance, inflow, outflow, closing_balance FROM money_account_daily_balance WHERE company_id = :c',
        ] as $name => $sql) {
            $state[$name] = (string) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) || ':' || COALESCE(md5(string_agg(r::text, ',' ORDER BY r::text)), '') FROM (".$sql.') r', ['c' => $company]);
            self::assertStringStartsNotWith('0:', $state[$name], $name);
        }
        $facade = static::getContainer()->get(CashFacade::class);
        $today = new \DateTimeImmutable('today');
        foreach (['RUB', 'USD'] as $currency) {
            $state[$currency] = [$facade->sumInflowExcludingTransfers($company, $today, $today, $currency), $facade->sumOutflowExcludingTransfers($company, $today, $today, $currency)];
        }

        return $state;
    }

    /** @return array<string, string> операция → состав разбивки */
    private function splits(string $company): array
    {
        /** @var array<string, string> $splits */
        $splits = $this->em()->getConnection()->fetchAllKeyValue("SELECT t.id, COALESCE(string_agg(s.cashflow_category_id || ':' || s.amount || ':' || s.source, ',' ORDER BY s.id), '-') FROM cash_transaction t LEFT JOIN cash_transaction_split s ON s.cash_transaction_id = t.id WHERE t.company_id = ? GROUP BY t.id ORDER BY t.id", [$company]);

        return $splits;
    }

    /**
     * @param list<string> $lines
     *
     * @return array<string, string> строка → ключ группы
     */
    private function groupKeys(array $lines): array
    {
        $rows = array_column($this->getJson($this->client, '/api/cash/assignment-queue?view=rows&limit=200')['rows'], 'group', 'id');

        return array_combine($lines, array_map(fn (string $line): string => $rows[$this->statement->id($line)], $lines));
    }

    /** @param list<string> $lines */
    private function assign(string $category, array $lines): string
    {
        $ids = array_map($this->statement->id(...), $lines);
        $plan = $this->send($this->client, 'POST', self::BATCHES, ['category_id' => (string) $this->statement->categories[$category]->getId(), 'ids' => $ids]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->send($this->client, 'POST', self::BATCHES.'/'.$plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $ids]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return $plan['id'];
    }
}
