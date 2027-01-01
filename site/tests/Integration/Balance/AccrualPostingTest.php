<?php

declare(strict_types=1);

namespace App\Tests\Integration\Balance;

use App\Balance\Application\AccrualReconciliation;
use App\Balance\Application\AccrualSettings;
use App\Balance\Application\BalanceLedgerService;
use App\Balance\Application\BalanceStructureService;
use App\Balance\Application\CashPostingSettings;
use App\Balance\Application\CashPresetAction;
use App\Balance\Application\CashPresetCatalog;
use App\Balance\Application\ProcessAccrualAction;
use App\Balance\Domain\Policy\BalanceStructurePolicy;
use App\Balance\EventListener\DispatchAccrualPostings;
use App\Balance\Exception\BalanceFieldsException;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Facade\BalanceFacade;
use App\Balance\Message\PostAccrualMessage;
use App\Balance\Repository\BalanceCategoryRepositoryInterface;
use App\Balance\Security\BalanceAccess;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Facade\CashFacade;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\CounterpartyFacade;
use App\Finance\Application\Action\EnsureDefaultPLTreeAction;
use App\Finance\Entity\Document;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\PLDocumentSource;
use App\Finance\Facade\FinanceFacade;
use App\Shared\Service\ActiveCompanyService;
use App\Tests\Integration\Finance\DocumentListFixturesTrait;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

/** Документ ОПиУ → отметка очереди → проводка Баланса: повтор, замена, сторно, закрытый месяц. */
final class AccrualPostingTest extends IntegrationTestCase
{
    use DocumentListFixturesTrait;

    private Company $company;
    private ProjectDirection $project;
    private string $id;
    private string $actor;
    private BalanceAccess $access;
    private BalanceLedgerService $ledger;
    private CashPostingSettings $cashSettings;
    private AccrualSettings $settings;
    private ProcessAccrualAction $process;
    /** @var array<string, string> */
    private array $accounts;
    private PLCategory $salary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->persistCompany(91);
        $this->project = $this->persistProject($this->company, 'Основной');
        $this->id = (string) $this->company->getId();
        $user = $this->company->getUser() ?? throw new \LogicException();
        $this->actor = (string) $user->getId();
        $c = self::getContainer();
        $c->get(EnsureDefaultPLTreeAction::class)($this->id);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $active = $this->createStub(ActiveCompanyService::class);
        $active->method('getActiveCompany')->willReturn($this->company);
        $this->access = new BalanceAccess($security, $c->get(CompanyFacade::class), $this->connection, $active);
        $this->ledger = new BalanceLedgerService($this->connection, $this->access);
        $this->ledger->configureBook($this->id, 'RUB', '2024-01-01', $this->actor);
        $c->get(BalanceFacade::class)->ensureStandardChart($this->id);
        $this->accounts = $this->connection->fetchAllKeyValue('SELECT code,id FROM balance_accounts WHERE company_id=?', [$this->id]);
        $opening = $this->ledger->saveDraft($this->id, $this->actor, 'opening', 'opening', '2024-01-01', 'Остатки', []);
        $this->ledger->post($this->id, $this->actor, $opening, 1, true);
        $categories = $c->get(BalanceCategoryRepositoryInterface::class);
        $structure = new BalanceStructureService($this->connection, $this->em, $categories, new BalanceStructurePolicy($categories), $this->access);
        $this->cashSettings = new CashPostingSettings($this->connection, $this->access, $c->get(BalanceFacade::class), $c->get(CashFacade::class), $structure, $c->get(CounterpartyFacade::class), $c->get(\App\Finance\Facade\PLCategoryFacade::class));
        $this->settings = new AccrualSettings($this->connection, $this->access, $this->cashSettings);
        $this->process = $c->get(ProcessAccrualAction::class);
        $salary = $this->em->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'code' => 'OVERHEAD_ADMIN_PAYROLL']);
        self::assertInstanceOf(PLCategory::class, $salary);
        $this->salary = $salary;
    }

    public function testExpenseIsPostedInItsMonthOnceAndFollowsTheDocument(): void
    {
        $this->enable();
        $document = $this->salary('100.00', '2024-01-31');
        $this->handle($document);
        $this->handle($document);

        self::assertSame(['payroll' => '10000', 'profit' => '-10000'], $this->balances());
        self::assertSame('2024-01-31', $this->connection->fetchOne("SELECT operation_date FROM balance_operations WHERE company_id=? AND request_key LIKE 'accrual:%'", [$this->id]));
        self::assertSame(1, $this->operations());
        self::assertStringNotContainsString((string) $document->getId(), (string) $this->connection->fetchOne('SELECT reason FROM balance_operations WHERE company_id=? AND request_key LIKE ?', [$this->id, 'accrual:%']));

        $line = $document->getOperations()->first();
        self::assertInstanceOf(\App\Finance\Entity\DocumentOperation::class, $line);
        $line->setAmount('70.00');
        $this->em->flush();
        $this->handle($document);
        self::assertSame(['payroll' => '7000', 'profit' => '-7000'], $this->balances());
        self::assertSame(3, $this->operations());

        $this->connection->update('documents', ['deleted_at' => '2024-02-01'], ['id' => $document->getId()]);
        $this->handle($document);
        self::assertSame(['payroll' => '0', 'profit' => '0'], $this->balances());
    }

    public function testPhysicalRemovalReversesThePosting(): void
    {
        $this->enable();
        $document = $this->salary('100.00', '2024-01-31');
        $id = (string) $document->getId();
        $this->handle($document);
        $this->em->remove($document);
        $this->em->flush();
        ($this->process)($this->id, $id);

        self::assertSame(['payroll' => '0', 'profit' => '0'], $this->balances());
    }

    public function testRollbackLeavesNoQueueMark(): void
    {
        $this->enable();
        $this->connection->beginTransaction();
        $this->salary('100.00', '2024-01-31');
        $this->connection->rollBack();

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM balance_accrual_sources WHERE company_id=?', [$this->id]));
    }

    public function testDocumentsBeforeTheStartMonthAreNotQueued(): void
    {
        $this->enable('2024-02-01');
        $this->salary('100.00', '2024-01-31');
        $this->salary('100.00', '2024-02-01');

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM balance_accrual_sources WHERE company_id=?', [$this->id]));
    }

    public function testMissingRuleWaitsAndIsPostedAfterTheRuleAppears(): void
    {
        $revision = $this->cashSettings->save($this->id, $this->actor, 0, [], true);
        $revision = $this->settings->start($this->id, $this->actor, $revision, '2024-01-01');
        $document = $this->salary('100.00', '2024-01-31');
        $this->handle($document);
        self::assertStringContainsString('Выберите счёт расчётов', (string) $this->failure($document));
        $this->cashSettings->save($this->id, $this->actor, $revision, [$this->key() => $this->accounts['ACC_PAYROLL']]);
        $this->handle($document);

        self::assertNull($this->failure($document));
        self::assertSame('10000', $this->balances()['payroll']);
    }

    public function testClosedMonthIsNotChanged(): void
    {
        $this->enable();
        $document = $this->salary('100.00', '2024-01-31');
        $this->handle($document);
        $this->connection->insert('balance_periods', ['id' => \Ramsey\Uuid\Uuid::uuid7()->toString(), 'company_id' => $this->id, 'month' => '2024-01-01', 'is_closed' => 1, 'changed_by' => $this->actor, 'reason' => 'Проверка', 'changed_at' => '2024-02-01']);
        $this->connection->update('documents', ['deleted_at' => '2024-02-01'], ['id' => $document->getId()]);
        $this->handle($document);

        self::assertStringContainsString('Период закрыт', (string) $this->failure($document));
        self::assertSame('10000', $this->balances()['payroll']);
    }

    public function testRuleChangeAfterClosingDoesNotBlockTheNextMonth(): void
    {
        $revision = $this->enable();
        $january = $this->salary('100.00', '2024-01-31');
        $this->handle($january);
        $this->closeJanuary();
        $this->cashSettings->save($this->id, $this->actor, $revision, [$this->key() => $this->accounts['ACC_AP_OTHER']]);
        $february = $this->salary('30.00', '2024-02-28');
        $this->handle($february);

        $report = $this->reconciliation()->report($this->id, '2024-02-29');
        self::assertSame([], $report['issues'] ?? null);
        self::assertSame('10000', $this->balance('ACC_PAYROLL'));
        self::assertSame('3000', $this->balance('ACC_AP_OTHER'));

        // Правка самого документа закрытого месяца по-прежнему видна.
        $line = $january->getOperations()->first();
        self::assertInstanceOf(\App\Finance\Entity\DocumentOperation::class, $line);
        $line->setAmount('70.00');
        $this->em->flush();
        self::assertFalse($this->reconciliation()->report($this->id, '2024-02-29')['matched'] ?? true);
        $this->handle($january);
        self::assertFalse($this->reconciliation()->report($this->id, '2024-02-29')['matched'] ?? true);
    }

    public function testRuleChangeInOpenMonthIsReported(): void
    {
        $revision = $this->enable();
        $this->handle($this->salary('100.00', '2024-01-31'));
        $this->cashSettings->save($this->id, $this->actor, $revision, [$this->key() => $this->accounts['ACC_AP_OTHER']]);

        self::assertFalse($this->reconciliation()->report($this->id, '2024-01-31')['matched'] ?? true);
    }

    public function testManualProfitChangeInvalidatesTheCheck(): void
    {
        $this->salary('100.00', '2024-01-31');
        $this->enable();
        $report = $this->reconciliation()->report($this->id, '2024-01-31');
        self::assertNotNull($report);
        $draft = $this->ledger->saveDraft($this->id, $this->actor, 'manual-profit', 'operation', '2024-01-20', 'Прибыль вручную', [
            ['accountId' => $this->accounts['ACC_RETAINED'], 'direction' => 'increase', 'amount' => '10.00'],
            ['accountId' => $this->accounts['ACC_PAYROLL'], 'direction' => 'decrease', 'amount' => '10.00'],
        ]);
        $this->connection->update('balance_accounts', ['allow_negative' => 1], ['company_id' => $this->id, 'id' => $this->accounts['ACC_PAYROLL']]);
        $this->ledger->post($this->id, $this->actor, $draft, 1);

        try {
            $this->reconciliation()->transfer($this->id, $this->actor, '2024-01-31', $report['digest']);
            self::fail('Ручная прибыль после проверки не замечена.');
        } catch (BalanceLedgerException $e) {
            self::assertSame(409, $e->statusCode);
        }
    }

    public function testAccrualRefusedByNegativeBalanceReturnsAfterAnotherPosting(): void
    {
        $revision = $this->enable();
        $sales = $this->em->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'code' => 'REV_NOT_SPP']);
        self::assertInstanceOf(PLCategory::class, $sales);
        $this->cashSettings->save($this->id, $this->actor, $revision, ['accrual:category:'.$sales->getId() => $this->accounts['ACC_PAYROLL']]);
        $this->connection->update('balance_accounts', ['allow_negative' => 0], ['company_id' => $this->id, 'id' => $this->accounts['ACC_PAYROLL']]);
        $income = $this->persistDocument('SALE', project: $this->project, operations: [[$sales, '60.00']], date: '2024-01-30');
        $this->handle($income);
        self::assertStringStartsWith(BalanceLedgerService::NEGATIVE_BALANCE, (string) $this->failure($income));
        self::assertNull($this->due($income));

        $this->handle($this->salary('100.00', '2024-01-30'));
        self::assertNotNull($this->due($income));
        $this->handle($income);
        self::assertSame('4000', $this->balances()['payroll']);
    }

    public function testAccrualMeetsThePostedPaymentAfterTheRuleChanged(): void
    {
        $revision = $this->enable();
        $document = $this->persistDocument('PREPAID', project: $this->project, operations: [[$this->salary, '1000.00']], currency: 'RUB', date: '2024-02-28', paidOn: '2024-01-10');
        $payment = $document->getCashTransaction() ?? throw new \LogicException();
        $source = self::getContainer()->get(CashFacade::class)->balanceSourcesByIds($this->id, '2024-01-01', '2024-12-31', [(string) $payment->getId()])[0];
        $key = CashPostingSettings::keys($source)[0][0];
        $money = (string) array_key_first($this->cashSettings->choices($this->id)['money']);
        $this->connection->executeStatement('UPDATE balance_accounts SET allow_negative=true WHERE company_id=?', [$this->id]);
        $revision = $this->cashSettings->save($this->id, $this->actor, $revision, [$key => $this->accounts['ACC_AP_OTHER']], null, $source['id']);
        $revision = $this->cashSettings->save($this->id, $this->actor, $revision, ['money:'.$payment->getMoneyAccount()->getId() => $money]);
        $this->connection->executeStatement('UPDATE balance_cash_sources SET due=CURRENT_TIMESTAMP WHERE company_id=?', [$this->id]);
        self::getContainer()->get(\App\Balance\Application\ProcessCashPostingAction::class)($this->id, (string) $payment->getId());
        self::assertSame('-100000', $this->balance('ACC_AP_OTHER'));
        $this->closeJanuary();
        $this->cashSettings->save($this->id, $this->actor, $revision, [$key => $this->accounts['ACC_PAYROLL']], null, $source['id']);
        $this->handle($document);

        self::assertNull($this->failure($document));
        self::assertSame('0', $this->balance('ACC_AP_OTHER'));
        self::assertSame('0', $this->balance('ACC_PAYROLL'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('splitPayments')]
    public function testSplitPaymentIsClosedByMatchingParts(CashDirection $direction, string $first, string $second, string $sign, bool $matches): void
    {
        $revision = $this->enable();
        $document = $this->persistDocument('SPLIT', project: $this->project, operations: [[$this->salary, '600.00']], currency: 'RUB', date: '2024-01-31', paidOn: '2024-01-10', direction: $direction);
        $payment = $document->getCashTransaction() ?? throw new \LogicException();
        $this->connection->executeStatement('UPDATE balance_accounts SET allow_negative=true WHERE company_id=?', [$this->id]);
        $this->cashSettings->save($this->id, $this->actor, $revision, [$this->key() => $this->accounts['ACC_ADVANCES_PAID']]);
        $money = (string) array_key_first($this->cashSettings->choices($this->id)['money']);
        $posted = $this->connection->transactional(fn (): ?string => $this->ledger->replaceCashPosting($this->id, $this->actor, null, '2024-01-10', 'Оплата', $payment->getId().':1', [
            ['accountId' => $money, 'direction' => CashDirection::INFLOW === $direction ? 'increase' : 'decrease', 'amount' => '1000.00'],
            ['accountId' => $this->accounts['ACC_ADVANCES_PAID'], 'direction' => CashDirection::INFLOW === $direction ? 'decrease' : 'increase', 'amount' => $first],
            ['accountId' => $this->accounts['ACC_PAYROLL'], 'direction' => CashDirection::INFLOW === $direction ? 'increase' : 'decrease', 'amount' => $second],
        ]));
        $this->connection->executeStatement('INSERT INTO balance_cash_sources(company_id,source_id,document_id) VALUES (?,?,?) ON CONFLICT(company_id,source_id) DO UPDATE SET document_id=EXCLUDED.document_id,due=NULL', [$this->id, $payment->getId(), $posted]);

        $accounts = self::getContainer()->get(\App\Balance\Infrastructure\Query\LedgerQuery::class)->paymentAccounts($this->id, [(string) $payment->getId()])[(string) $payment->getId()];
        self::assertEquals([$this->accounts['ACC_ADVANCES_PAID'] => $sign.$first, $this->accounts['ACC_PAYROLL'] => $sign.$second], $accounts);
        if (CashDirection::OUTFLOW === $direction) {
            $this->handle($document);
            $matches ? self::assertNull($this->failure($document)) : self::assertStringContainsString('совпасть с частями оплаты', (string) $this->failure($document));
            self::assertSame($matches ? '0' : bcmul($first, '100', 0), $this->balance('ACC_ADVANCES_PAID'));
        }
    }

    /** @return iterable<string, array{CashDirection, string, string, string, bool}> */
    public static function splitPayments(): iterable
    {
        yield 'часть совпала' => [CashDirection::OUTFLOW, '600.00', '400.00', '-', true];
        yield 'часть меньше строки' => [CashDirection::OUTFLOW, '500.00', '500.00', '-', false];
        yield 'поступление' => [CashDirection::INFLOW, '600.00', '400.00', '', true];
    }

    public function testPresetAsksToAllowNegativeOnThePairedAccount(): void
    {
        $rent = $this->em->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'code' => 'OVERHEAD_PROD_RENT']);
        self::assertInstanceOf(PLCategory::class, $rent);
        $category = new \App\Cash\Entity\Transaction\CashflowCategory(\Ramsey\Uuid\Uuid::uuid7()->toString(), $this->company);
        $category->setName('Аренда')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::OUTFLOW);
        $category->assignGroupCode('OP_OUT_RENT');
        $this->em->persist($category);
        $this->em->flush();
        $c = self::getContainer();
        $action = new CashPresetAction($c->get(CashPresetCatalog::class), $this->cashSettings, $c->get(CashFacade::class), $c->get(\App\Balance\Infrastructure\Query\LedgerQuery::class));
        $keys = ['category:out:'.$category->getId(), 'accrual:category:'.$rent->getId()];
        $account = $this->accounts['ACC_ADVANCES_PAID'];
        $revision = $this->cashSettings->save($this->id, $this->actor, 0, [$keys[0] => $account]);
        self::assertSame([$account], array_keys($action->preview($this->id, [$keys[1] => $account])['denied']));

        $this->cashSettings->save($this->id, $this->actor, $revision, [$keys[0] => '', $keys[1] => $account]);
        self::assertSame([$account], array_keys($action->preview($this->id, [$keys[0] => $account])['denied']));
    }

    public function testDocumentChangedDuringTheReportIsNoticed(): void
    {
        $this->enable();
        $document = $this->salary('100.00', '2024-01-31');
        $this->handle($document);
        $report = $this->reconciliation($this->changing(fn () => $this->connection->update('document_operations', ['amount' => '70.00'], ['document_id' => $document->getId()])))->report($this->id, '2024-01-31');

        self::assertNotNull($report);
        self::assertFalse($report['matched']);
        self::assertSame([(string) $document->getId() => '2024-01-31 · Ожидает обработки'], $report['issues']);
    }

    public function testDocumentMovedIntoThePeriodDuringTheReportIsNoticed(): void
    {
        $this->enable();
        $this->handle($this->salary('100.00', '2024-01-31'));
        $moved = $this->salary('30.00', '2024-02-28');
        $this->handle($moved);
        $report = $this->reconciliation($this->changing(fn () => $this->connection->update('documents', ['date' => '2024-01-15'], ['id' => $moved->getId()])))->report($this->id, '2024-01-31');

        self::assertNotNull($report);
        self::assertFalse($report['matched']);
        self::assertSame([(string) $moved->getId()], array_keys($report['issues']));
    }

    public function testRefusedDocumentsDoNotCrowdOutNewOnes(): void
    {
        $this->enable();
        $refused = $this->salary('100.00', '2024-01-10');
        $fresh = $this->salary('50.00', '2024-01-20');
        $this->connection->update('balance_accrual_sources', ['due' => null, 'failure' => 'Отказ'], ['company_id' => $this->id, 'source_id' => $refused->getId()]);
        $this->connection->delete('balance_accrual_sources', ['company_id' => $this->id, 'source_id' => $fresh->getId()]);

        self::assertSame([(string) $fresh->getId(), (string) $refused->getId()], $this->reconciliation()->report($this->id, '2024-01-31')['ready'] ?? null);
    }

    public function testSuggestedAccrualAccountFollowsTheSavedPaymentRule(): void
    {
        $rent = $this->em->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'code' => 'OVERHEAD_PROD_RENT']);
        self::assertInstanceOf(PLCategory::class, $rent);
        $key = 'accrual:category:'.$rent->getId();
        $payment = new \App\Cash\Entity\Transaction\CashflowCategory(\Ramsey\Uuid\Uuid::uuid7()->toString(), $this->company);
        $payment->setName('Аренда')->setOperationType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::OUTFLOW);
        $payment->assignGroupCode('OP_OUT_RENT');
        $this->em->persist($payment);
        $this->em->flush();
        $catalog = self::getContainer()->get(CashPresetCatalog::class);
        self::assertSame($this->accounts['ACC_SERVICES'], $catalog->accruals($this->id)['suggestions'][$key]);

        $paymentKey = 'category:out:'.$payment->getId();
        self::assertSame($this->accounts['ACC_SERVICES'], $catalog->build($this->id)['suggestions'][$paymentKey]);

        $revision = $this->cashSettings->save($this->id, $this->actor, 0, [$paymentKey => $this->accounts['ACC_AP_SUPPLIERS']]);
        self::assertSame($this->accounts['ACC_AP_SUPPLIERS'], $catalog->accruals($this->id)['suggestions'][$key]);

        $this->cashSettings->save($this->id, $this->actor, $revision, [$paymentKey => '', $key => $this->accounts['ACC_AP_SUPPLIERS']]);
        self::assertSame($this->accounts['ACC_AP_SUPPLIERS'], $catalog->build($this->id)['suggestions'][$paymentKey]);
    }

    public function testHistoryIsTransferredByCheckedDigest(): void
    {
        $old = $this->salary('100.00', '2024-01-31');
        $this->enable();
        $reconciliation = $this->reconciliation();
        $report = $reconciliation->report($this->id, '2024-01-31');
        self::assertNotNull($report);
        self::assertSame([(string) $old->getId()], $report['ready']);
        self::assertFalse($report['matched']);
        $this->salary('5.00', '2024-01-30');
        try {
            $reconciliation->transfer($this->id, $this->actor, '2024-01-31', $report['digest']);
            self::fail('Устаревшая проверка принята.');
        } catch (BalanceLedgerException $e) {
            self::assertSame(409, $e->statusCode);
        }
        $report = $reconciliation->report($this->id, '2024-01-31');
        self::assertNotNull($report);
        self::assertSame(1, $reconciliation->transfer($this->id, $this->actor, '2024-01-31', $report['digest']));
        foreach ($this->connection->fetchFirstColumn('SELECT source_id FROM balance_accrual_sources WHERE company_id=?', [$this->id]) as $id) {
            ($this->process)($this->id, $id);
        }
        $report = $reconciliation->report($this->id, '2024-01-31');

        self::assertTrue($report['matched'] ?? false);
        self::assertSame('10500', $this->balances()['payroll']);
    }

    public function testAccrualFollowsTheAccountOfItsPayment(): void
    {
        $revision = $this->enable();
        $document = $this->persistDocument('PAID', project: $this->project, operations: [[$this->salary, '1000.00']], currency: 'RUB', date: '2024-01-31', paidOn: '2024-02-10');
        $payment = $document->getCashTransaction() ?? throw new \LogicException();
        $this->handle($document);
        self::assertSame('Сначала назначьте счёт связанной оплате.', $this->failure($document));

        $source = self::getContainer()->get(CashFacade::class)->balanceSourcesByIds($this->id, '2024-01-01', '2024-12-31', [(string) $payment->getId()])[0];
        $this->cashSettings->save($this->id, $this->actor, $revision, [CashPostingSettings::keys($source)[0][0] => $this->accounts['ACC_AP_OTHER']], null, $source['id']);
        $this->handle($document);

        self::assertNull($this->failure($document));
        self::assertSame('100000', $this->balance('ACC_AP_OTHER'));
        self::assertSame('0', $this->balance('ACC_PAYROLL'));
    }

    public function testManualReversalIsRefused(): void
    {
        $this->enable();
        $document = $this->salary('100.00', '2024-01-31');
        $this->handle($document);
        $posted = (string) $this->connection->fetchOne('SELECT document_id FROM balance_accrual_sources WHERE company_id=?', [$this->id]);
        $this->expectExceptionMessage('Измените исходный документ ОПиУ');
        $this->ledger->reverse($this->id, $this->actor, $posted, '2024-02-01', 'Ошибка', 'manual');
    }

    public function testManualDocumentsWarnButDoNotBlockClosing(): void
    {
        $revision = $this->enable();
        $deal = $this->salary('100.00', '2024-01-31');
        $deal->setSource(PLDocumentSource::DEALS);
        $this->em->flush();
        // Сделка до передачи истории: в очереди её нет.
        $this->connection->delete('balance_accrual_sources', ['company_id' => $this->id, 'source_id' => $deal->getId()]);
        $foreign = $this->persistDocument('USD', project: $this->project, operations: [[$this->salary, '10.00']], currency: 'USD', date: '2024-01-20', paidOn: '2024-01-20');
        self::assertFalse($this->reconciliation()->report($this->id, '2024-01-31')['matched'] ?? true, 'Необработанная отметка ещё ждёт.');
        $this->handle($foreign);

        $report = $this->reconciliation()->report($this->id, '2024-01-31');
        self::assertNotNull($report);
        self::assertSame([true, 0, [], 2, '-100.00', 1], [$report['matched'], $report['missing'], $report['ready'], $report['manual'], $report['manualSum'], $report['manualPartial']]);
        self::assertEqualsCanonicalizing([(string) $deal->getId(), (string) $foreign->getId()], array_keys($report['manualIssues']));
        self::assertStringContainsString('нет курса', $report['manualIssues'][(string) $foreign->getId()]);
        $checks = self::getContainer()->get(\App\Balance\Application\PeriodChecks::class);
        $view = $checks->inspect($this->id, '2024-01-01', '2024-01-01');
        self::assertTrue($view['checks']['accruals']);
        self::assertSame([2, null], [$view['manual'], $view['accruals']], 'Суммы видит только тот, кто управляет Балансом.');

        // Исправимая ошибка закрытие по-прежнему блокирует.
        $this->cashSettings->save($this->id, $this->actor, $revision, [$this->key() => '']);
        $this->salary('5.00', '2024-01-10');
        self::assertFalse($this->reconciliation()->report($this->id, '2024-01-31')['matched'] ?? true);

        $this->closeJanuary();
        self::assertSame(0, $this->reconciliation()->report($this->id, '2024-02-29')['manual'] ?? null, 'Закрытый месяц больше не предупреждает.');
    }

    public function testPostedDocumentThatBecameManualIsReversedByTransfer(): void
    {
        $this->enable();
        $document = $this->salary('100.00', '2024-01-31');
        $this->handle($document);
        $this->salary->setWeightInParent('0.5000');
        $this->em->flush();
        $report = $this->reconciliation()->report($this->id, '2024-01-31');
        self::assertNotNull($report);
        self::assertSame([false, 1, 0, [(string) $document->getId()]], [$report['matched'], $report['missing'], $report['manual'], $report['ready']]);

        $this->reconciliation()->transfer($this->id, $this->actor, '2024-01-31', $report['digest']);
        $this->handle($document);
        self::assertSame(['payroll' => '0', 'profit' => '0'], $this->balances());
        self::assertStringContainsString('не полной суммой', (string) $this->failure($document));
        $report = $this->reconciliation()->report($this->id, '2024-01-31');
        self::assertNotNull($report);
        self::assertSame([true, 1, '0.00', 1], [$report['matched'], $report['manual'], $report['manualSum'], $report['manualPartial']]);

        $manage = self::getContainer()->get(\App\Balance\Application\PeriodChecks::class)->inspect($this->id, '2024-01-01', '2024-01-01', true);
        self::assertSame(['0', 1], [$manage['accruals']['manualAmount'] ?? null, $manage['accruals']['manualPartial'] ?? null]);
        $close = new \App\Balance\Application\BalancePeriodAction($this->connection, $this->access, self::getContainer()->get(\App\Balance\Application\PeriodChecks::class));
        $close($this->id, $this->actor, '2024-01-01', true, 'Готово');
        self::assertSame('1', $this->connection->fetchOne("SELECT changes->>'manual' FROM balance_audit_events WHERE company_id=? AND object_type='period' AND action='closed'", [$this->id]));
    }

    public function testCyclicProfitFormulaBlocksClosing(): void
    {
        $this->enable();
        $profit = $this->em->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'code' => 'NET_PROFIT']);
        self::assertInstanceOf(PLCategory::class, $profit);
        $profit->setFormula('EBITDA + NET_PROFIT');
        $this->em->flush();
        $this->handle($this->salary('100.00', '2024-01-31'));
        $report = $this->reconciliation()->report($this->id, '2024-01-31');

        self::assertNotNull($report);
        self::assertSame([false, 1, 0], [$report['matched'], $report['missing'], $report['manual']]);
    }

    public function testLostRightsStopAccruals(): void
    {
        $this->enable();
        $document = $this->salary('100.00', '2024-01-31');
        $stranger = $this->persistCompany(92)->getUser()?->getId();
        $this->connection->executeStatement("UPDATE balance_books SET cash_settings=jsonb_set(cash_settings,'{owner}',to_jsonb(?::text)) WHERE company_id=?", [$stranger, $this->id]);
        $this->handle($document);

        self::assertNull($this->cashSettings->read($this->id)['owner']);
        self::assertSame(0, $this->operations());
    }

    public function testAccrualMovesWhenThePaymentAccountChanges(): void
    {
        $revision = $this->enable();
        $document = $this->persistDocument('PAID', project: $this->project, operations: [[$this->salary, '1000.00']], currency: 'RUB', date: '2024-01-31', paidOn: '2024-02-10');
        $payment = (string) $document->getCashTransaction()?->getId();
        $cash = self::getContainer()->get(CashFacade::class);
        $source = $cash->balanceSourcesByIds($this->id, '2024-01-01', '2024-12-31', [$payment])[0];
        $key = CashPostingSettings::keys($source)[0][0];
        $revision = $this->cashSettings->save($this->id, $this->actor, $revision, [$key => $this->accounts['ACC_PAYROLL']], null, $payment);
        $money = (string) array_key_first($this->cashSettings->choices($this->id)['money']);
        // Оплата и начисление переезжают по очереди: между ними счёт расчётов уходит в минус.
        foreach ([$money, $this->accounts['ACC_AP_OTHER']] as $account) {
            $this->connection->update('balance_accounts', ['allow_negative' => 1], ['company_id' => $this->id, 'id' => $account]);
        }
        $revision = $this->cashSettings->save($this->id, $this->actor, $revision, ['money:'.$document->getCashTransaction()?->getMoneyAccount()->getId() => $money]);
        $this->handle($document);
        self::assertSame('100000', $this->balance('ACC_PAYROLL'));

        $this->cashSettings->save($this->id, $this->actor, $revision, [$key => $this->accounts['ACC_AP_OTHER']], null, $payment);
        $this->connection->executeStatement('UPDATE balance_cash_sources SET due=CURRENT_TIMESTAMP WHERE company_id=? AND source_id=?', [$this->id, $payment]);
        self::getContainer()->get(\App\Balance\Application\ProcessCashPostingAction::class)($this->id, $payment);
        self::assertNotNull($this->due($document), (string) $this->connection->fetchOne('SELECT failure FROM balance_cash_sources WHERE source_id=?', [$payment]));
        $this->handle($document);

        // Оплата закрыла начисление на новом счёте, на прежнем не осталось ничего.
        self::assertSame(['payroll' => '0', 'profit' => '-100000'], $this->balances());
        self::assertSame('0', $this->balance('ACC_AP_OTHER'));
    }

    public function testRecreatedMarketplaceDocumentLeavesOnePosting(): void
    {
        $revision = $this->enable();
        $this->cashSettings->save($this->id, $this->actor, $revision, ['accrual:source:marketplace_wb' => $this->accounts['ACC_AP_OTHER']]);
        $first = $this->marketplace('100.00');
        $this->handle($first);
        $firstId = (string) $first->getId();
        $this->em->remove($first);
        $this->em->flush();
        $second = $this->marketplace('130.00');
        ($this->process)($this->id, $firstId);
        $this->handle($second);

        self::assertSame('13000', $this->balance('ACC_AP_OTHER'));
        self::assertSame('0', $this->balance('ACC_PAYROLL'));
    }

    public function testDraftIsPostedOnlyAfterActivation(): void
    {
        $this->enable();
        $document = $this->salary('100.00', '2024-01-31');
        $document->setStatus(DocumentStatus::DRAFT);
        $this->em->flush();
        $this->handle($document);
        self::assertSame(0, $this->operations());
        $document->setStatus(DocumentStatus::ACTIVE);
        $this->em->flush();
        $this->handle($document);

        self::assertSame('10000', $this->balances()['payroll']);
    }

    public function testForeignCompanyIsNeitherReadNorConfigured(): void
    {
        $revision = $this->enable();
        $foreign = $this->persistCompany(93);
        $category = $this->persistCategory($foreign, 'Чужая', \App\Finance\Enum\PLFlow::EXPENSE);
        $document = $this->persistDocument('FOREIGN', company: $foreign, operations: [[$category, '50.00']], date: '2024-01-31');
        $this->connection->insert('balance_accrual_sources', ['company_id' => $this->id, 'source_id' => $document->getId(), 'due' => '2024-01-31']);
        $this->handle($document);
        self::assertSame(0, $this->operations());

        try {
            $this->cashSettings->save($this->id, $this->actor, $revision, ['accrual:category:'.$category->getId() => $this->accounts['ACC_PAYROLL']]);
            self::fail('Принята статья чужой компании.');
        } catch (BalanceFieldsException $e) {
            self::assertSame('Проверьте доступность статьи и счета в этой компании.', $e->getMessage());
        }
        self::assertSame($revision, $this->cashSettings->read($this->id)['revision']);
    }

    public function testStartMonthAndRevisionAreValidated(): void
    {
        $revision = $this->cashSettings->save($this->id, $this->actor, 0, [], true);
        foreach (['2023-12-01' => 'раньше учёта', '2024-01-15' => 'Выберите месяц', '2999-01-01' => 'не позже текущего'] as $month => $message) {
            try {
                $this->settings->start($this->id, $this->actor, $revision, $month);
                self::fail('Принят месяц '.$month);
            } catch (BalanceLedgerException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        $next = $this->settings->start($this->id, $this->actor, $revision, '2024-01-01');
        try {
            $this->settings->start($this->id, $this->actor, $revision, '2024-02-01');
            self::fail('Принята устаревшая версия.');
        } catch (BalanceLedgerException $e) {
            self::assertSame(409, $e->statusCode);
        }
        $next = $this->cashSettings->save($this->id, $this->actor, $next, [$this->key() => $this->accounts['ACC_PAYROLL']]);
        $this->handle($this->salary('100.00', '2024-01-31'));
        $this->expectExceptionMessage('уже проведены');
        $this->settings->start($this->id, $this->actor, $next, '2024-02-01');
    }

    public function testUnpostedAccrualBlocksClosingTheMonth(): void
    {
        $this->enable();
        $document = $this->salary('100.00', '2024-01-31');
        $checks = self::getContainer()->get(\App\Balance\Application\PeriodChecks::class);
        $before = $checks->inspect($this->id, '2024-01-01', '2024-01-01', true);
        self::assertFalse($before['checks']['accruals']);
        self::assertSame('Сначала проведите начисления ОПиУ за месяц.', $before['error']);
        $this->handle($document);
        $after = $checks->inspect($this->id, '2024-01-01', '2024-01-01', true);

        self::assertTrue($after['checks']['accruals']);
        self::assertNull($after['error']);
        self::assertSame(['total' => 1, 'missing' => 0, 'cost' => '0.00', 'manualProfit' => 0, 'manualPartial' => 0, 'manualAmount' => '0'], $after['accruals']);
    }

    public function testDispatcherLeasesDueSourcesOnce(): void
    {
        $this->enable();
        $document = $this->salary('100.00', '2024-01-31');
        $this->connection->update('balance_accrual_sources', ['due' => '2024-01-31'], ['company_id' => $this->id]);
        $sent = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$sent): Envelope {
            $sent[] = $message;

            return new Envelope($message);
        });
        $worker = new Worker(['async_pipeline' => new InMemoryTransport()], $bus);
        foreach ([1, 2] as $ignored) {
            (new DispatchAccrualPostings($this->connection, $bus, new NullLogger()))(new WorkerRunningEvent($worker, true));
        }

        self::assertEquals([new PostAccrualMessage($this->id, (string) $document->getId())], $sent);
    }

    public function testMovedLineRequeuesBothDocuments(): void
    {
        $this->enable();
        $from = $this->salary('100.00', '2024-01-31');
        $to = $this->salary('30.00', '2024-01-31');
        $this->handle($from);
        $this->handle($to);
        $this->connection->update('document_operations', ['document_id' => $to->getId()], ['document_id' => $from->getId()]);

        self::assertNotNull($this->due($from));
        self::assertNotNull($this->due($to));
    }

    public function testStoppedAccrualsResumeFromTheSameMonthAfterItIsClosed(): void
    {
        $revision = $this->enable();
        $this->handle($this->salary('100.00', '2024-01-31'));
        $this->closeJanuary();
        $revision = $this->settings->start($this->id, $this->actor, $revision, null);
        self::assertNull($this->cashSettings->read($this->id)['accrualFrom'] ?? null);
        $this->settings->start($this->id, $this->actor, $revision, '2024-01-01');

        self::assertSame('2024-01-01', $this->connection->fetchOne("SELECT cash_settings->>'accrualFrom' FROM balance_books WHERE company_id=?", [$this->id]));
        self::assertSame('10000', $this->balances()['payroll']);
    }

    public function testFirstStartInClosedMonthIsRefused(): void
    {
        $revision = $this->cashSettings->save($this->id, $this->actor, 0, [], true);
        $this->closeJanuary();
        $this->expectExceptionMessage('Месяц начала закрыт');
        $this->settings->start($this->id, $this->actor, $revision, '2024-01-01');
    }

    /** Удаление, совершённое после чтения документов, видно в очереди: её читают последней. */
    public function testReportReadsPendingPostingsAfterDocuments(): void
    {
        $this->enable();
        $kept = $this->salary('100.00', '2024-01-31');
        $gone = $this->salary('30.00', '2024-01-31');
        $this->handle($kept);
        $this->handle($gone);
        $this->connection->update('documents', ['deleted_at' => '2024-02-01'], ['id' => $gone->getId()]);
        $this->connection->executeStatement('UPDATE balance_accrual_sources SET due=CURRENT_TIMESTAMP WHERE company_id=?', [$this->id]);
        $report = self::getContainer()->get(AccrualReconciliation::class)->report($this->id, '2024-01-31');

        self::assertNotNull($report);
        self::assertSame(1, $report['total']);
        self::assertSame(2, $report['missing']);
        self::assertSame([(string) $kept->getId(), (string) $gone->getId()], array_keys($report['issues']));
    }

    public function testPresetAppliesPaymentAndAccrualRulesTogether(): void
    {
        $this->connection->update('balance_accounts', ['allow_negative' => 0], ['company_id' => $this->id, 'code' => 'ACC_PAYROLL']);
        $c = self::getContainer();
        $query = $c->get(\App\Balance\Infrastructure\Query\LedgerQuery::class);
        $catalog = $c->get(CashPresetCatalog::class);
        $action = new CashPresetAction($catalog, $this->cashSettings, $c->get(CashFacade::class), $query);
        $changes = $catalog->accruals($this->id)['suggestions'];
        self::assertSame($this->accounts['ACC_PAYROLL'], $changes[$this->key()]);
        self::assertSame($this->accounts['ACC_AR_WB'], $changes['accrual:source:marketplace_wb']);
        $preview = $action->preview($this->id, $changes);
        self::assertSame([$this->accounts['ACC_PAYROLL'] => 'Зарплата к выплате'], $preview['denied']);
        try {
            $action->apply($this->id, $this->actor, 0, $changes, $preview['digest'], [$this->accounts['ACC_MAIN_BANK']]);
            self::fail('Минус разрешён счёту вне предпросмотра.');
        } catch (BalanceLedgerException $e) {
            self::assertStringContainsString('только счетам расчётов', $e->getMessage());
        }
        $action->apply($this->id, $this->actor, 0, $changes, $preview['digest'], [$this->accounts['ACC_PAYROLL']]);
        self::assertEquals($changes, $this->cashSettings->read($this->id)['rules']);
        self::assertTrue((bool) $this->connection->fetchOne("SELECT allow_negative FROM balance_accounts WHERE company_id=? AND code='ACC_PAYROLL'", [$this->id]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM balance_audit_events WHERE company_id=? AND object_id=? AND action='update' AND author_id=?", [$this->id, $this->accounts['ACC_PAYROLL'], $this->actor]));
        self::assertSame([], $catalog->accruals($this->id)['suggestions']);
        $action->undo($this->id, $this->actor, 1);
        self::assertSame([], $this->cashSettings->read($this->id)['rules']);
    }

    private function reconciliation(?\Doctrine\DBAL\Connection $db = null): AccrualReconciliation
    {
        $c = self::getContainer();

        return new AccrualReconciliation($db ?? $this->connection, $this->access, $this->cashSettings, $c->get(\App\Balance\Infrastructure\Query\LedgerQuery::class), $c->get(FinanceFacade::class), $c->get(\App\Balance\Application\AccrualCalculator::class));
    }

    /** Соединение сверки: `$change` срабатывает сразу после того, как она прочитала отметки порции. */
    private function changing(\Closure $change): \Doctrine\DBAL\Connection
    {
        $db = $this->createStub(\Doctrine\DBAL\Connection::class);
        $db->method('fetchFirstColumn')->willReturnCallback($this->connection->fetchFirstColumn(...));
        $db->method('fetchAllAssociativeIndexed')->willReturnCallback(function (string $sql, array $params = [], array $types = []) use (&$change): array {
            $rows = $this->connection->fetchAllAssociativeIndexed($sql, $params, $types);
            if (null !== $change) {
                $change();
                $change = null;
            }

            return $rows;
        });

        return $db;
    }

    private function closeJanuary(): void
    {
        $this->connection->insert('balance_periods', ['id' => \Ramsey\Uuid\Uuid::uuid7()->toString(), 'company_id' => $this->id, 'month' => '2024-01-01', 'is_closed' => 1, 'changed_by' => $this->actor, 'reason' => 'Проверка', 'changed_at' => '2024-02-01']);
    }

    private function marketplace(string $cost): Document
    {
        $document = $this->persistDocument('WB', project: $this->project, operations: [[$this->salary, $cost]], date: '2024-01-31');
        $document->setSource(PLDocumentSource::MARKETPLACE_WB);
        $this->em->flush();

        return $document;
    }

    private function due(Document $document): ?string
    {
        return $this->connection->fetchOne('SELECT due FROM balance_accrual_sources WHERE company_id=? AND source_id=?', [$this->id, $document->getId()]) ?: null;
    }

    private function enable(string $month = '2024-01-01'): int
    {
        $revision = $this->cashSettings->save($this->id, $this->actor, 0, [], true);
        $revision = $this->cashSettings->save($this->id, $this->actor, $revision, [$this->key() => $this->accounts['ACC_PAYROLL']]);

        return $this->settings->start($this->id, $this->actor, $revision, $month);
    }

    private function key(): string
    {
        return 'accrual:category:'.$this->salary->getId();
    }

    private function salary(string $amount, string $date): Document
    {
        return $this->persistDocument('SALARY', project: $this->project, operations: [[$this->salary, $amount]], date: $date);
    }

    private function handle(Document $document): void
    {
        ($this->process)($this->id, (string) $document->getId());
    }

    private function failure(Document $document): ?string
    {
        return $this->connection->fetchOne('SELECT failure FROM balance_accrual_sources WHERE company_id=? AND source_id=?', [$this->id, $document->getId()]) ?: null;
    }

    private function operations(): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM balance_operations WHERE company_id=? AND request_key LIKE 'accrual:%'", [$this->id]);
    }

    /** @return array{payroll:string,profit:string} */
    private function balances(): array
    {
        return ['payroll' => $this->balance('ACC_PAYROLL'), 'profit' => $this->balance('ACC_RETAINED')];
    }

    private function balance(string $code): string
    {
        return (string) $this->connection->fetchOne('SELECT balance FROM balance_account_states WHERE company_id=? AND account_id=?', [$this->id, $this->accounts[$code]]);
    }
}
