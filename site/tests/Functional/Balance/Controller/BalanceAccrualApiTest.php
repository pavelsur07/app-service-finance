<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Balance\Application\ProcessAccrualAction;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Company\Entity\Company;
use App\Finance\Application\Action\EnsureDefaultPLTreeAction;
use App\Finance\Entity\PLCategory;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Integration\Finance\DocumentListFixturesTrait;
use App\Tests\Support\Balance\BalanceCashApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

final class BalanceAccrualApiTest extends WebTestCaseBase
{
    use BalanceCashApi;
    use DocumentListFixturesTrait;

    private const string ACCRUALS = '/api/balance/accruals';

    private Company $company;
    private EntityManagerInterface $em;

    public function testRulesStartTransferAndStop(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $id = (string) $company->getId();
        self::getContainer()->get(EnsureDefaultPLTreeAction::class)($id);
        $this->em = $this->em();
        $this->company = $this->managed($company);
        $salary = $this->em->getRepository(PLCategory::class)->findOneBy(['company' => $id, 'code' => 'OVERHEAD_ADMIN_PAYROLL']);
        self::assertInstanceOf(PLCategory::class, $salary);
        $start = substr((string) $this->em->getConnection()->fetchOne('SELECT start_date FROM balance_books WHERE company_id=?', [$id]), 0, 7);
        $through = (new \DateTimeImmutable($start.'-01'))->format('Y-m-t');
        $document = (string) $this->persistDocument('ЗП', project: $this->persistProject($this->company, 'Основной'), operations: [[$salary, '100.00']], date: $through)->getId();
        $key = 'accrual:category:'.$salary->getId();

        $view = $this->ok($client, 'GET', self::ACCRUALS);
        self::assertSame([false, null, 'Сначала включите автоматическое проведение ДДС.'], [$view['enabled'], $view['from'], $view['blocked']]);
        $rows = array_column($view['rules'], null, 'key');
        self::assertSame([null, $accounts['ACC_PAYROLL']], [$rows[$key]['accountId'], $rows[$key]['suggested']]);
        self::assertSame('source', $rows['accrual:source:marketplace_wb']['kind']);
        self::assertNotContains('Продажи с СПП', array_column($view['rules'], 'name'));
        self::assertNotContains('Себестоимость продаж', array_column($view['rules'], 'name'));

        $this->ok($client, 'POST', self::CASH.'/automation', ['revision' => 0, 'enabled' => true]);
        $this->ok($client, 'PUT', self::CASH.'/rules', ['revision' => 1, 'changes' => [['key' => $key, 'accountId' => $accounts['ACC_PAYROLL']]]]);
        $this->fails($client, 422, 'balance_validation_failed', 'GET', self::ACCRUALS.'/transfer?through='.$through);
        $this->fails($client, 422, 'balance_validation_failed', 'POST', self::ACCRUALS.'/automation', ['revision' => 2, 'enabled' => true, 'from' => null]);
        $this->fails($client, 409, 'balance_conflict', 'POST', self::ACCRUALS.'/automation', ['revision' => 1, 'enabled' => true, 'from' => $start]);
        $this->ok($client, 'POST', self::ACCRUALS.'/automation', ['revision' => 2, 'enabled' => true, 'from' => $start]);

        $report = $this->ok($client, 'GET', self::ACCRUALS.'/transfer?through='.$through);
        self::assertSame([1, 1, 1, '0', 0], [$report['total'], $report['missing'], $report['ready'], $report['cost'], $report['manualProfit']]);
        $this->fails($client, 409, 'balance_conflict', 'POST', self::ACCRUALS.'/transfer', ['date' => $through, 'digest' => 'old']);
        self::assertSame(1, $this->ok($client, 'POST', self::ACCRUALS.'/transfer', ['date' => $through, 'digest' => $report['digest']])['queued']);
        self::getContainer()->get(ProcessAccrualAction::class)($id, $document);
        $posting = $this->ok($client, 'GET', self::ACCRUALS.'/documents/'.$document);
        self::assertSame([false, null], [$posting['waiting'], $posting['failure']]);
        $row = array_column($this->ok($client, 'GET', '/api/balance/documents')['items'], null, 'id')[$posting['document']['id']];
        self::assertSame([false, null, true, $document], [$row['fromCash'], $row['cashSource'], $row['fromAccrual'], $row['accrualSource']]);
        self::assertSame(['document' => null, 'waiting' => false, 'failure' => null], $this->ok($client, 'GET', self::ACCRUALS.'/documents/'.Uuid::uuid7()->toString()));
        self::assertTrue($this->ok($client, 'GET', self::ACCRUALS.'/transfer?through='.$through)['matched']);

        $this->ok($client, 'POST', self::ACCRUALS.'/automation', ['revision' => 3, 'enabled' => false, 'from' => null]);
        $view = $this->ok($client, 'GET', self::ACCRUALS);
        self::assertSame([false, null, $start], [$view['enabled'], $view['from'], substr((string) $view['start'], 0, 7)]);
    }

    public function testPresetAsksToAllowNegativeAndOldClientsStillApply(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        self::getContainer()->get(EnsureDefaultPLTreeAction::class)((string) $company->getId());
        $this->em()->getConnection()->update('balance_accounts', ['allow_negative' => 0], ['id' => $accounts['ACC_PAYROLL']]);
        $row = array_values(array_filter($this->ok($client, 'GET', self::ACCRUALS)['rules'], static fn (array $rule): bool => $accounts['ACC_PAYROLL'] === $rule['suggested']))[0];
        $changes = [['key' => $row['key'], 'accountId' => $row['suggested']]];
        $preview = $this->ok($client, 'POST', self::CASH.'/preset/preview', ['revision' => 0, 'changes' => $changes]);
        self::assertSame([$accounts['ACC_PAYROLL']], array_column($preview['negative'], 'id'));
        $apply = ['revision' => 0, 'changes' => $changes, 'digest' => $preview['digest']];
        $this->fails($client, 422, 'balance_validation_failed', 'POST', self::CASH.'/preset/apply', $apply + ['allowNegative' => [$accounts['ACC_MAIN_BANK']]]);
        $this->ok($client, 'POST', self::CASH.'/preset/apply', $apply);
        self::assertFalse((bool) $this->em()->getConnection()->fetchOne('SELECT allow_negative FROM balance_accounts WHERE id=?', [$accounts['ACC_PAYROLL']]));
        $this->ok($client, 'POST', self::CASH.'/preset/undo', ['revision' => 1]);
        $apply = ['revision' => 2, 'digest' => $this->ok($client, 'POST', self::CASH.'/preset/preview', ['revision' => 2, 'changes' => $changes])['digest']] + $apply;
        $this->ok($client, 'POST', self::CASH.'/preset/apply', $apply + ['allowNegative' => [$accounts['ACC_PAYROLL']]]);
        self::assertTrue((bool) $this->em()->getConnection()->fetchOne('SELECT allow_negative FROM balance_accounts WHERE id=?', [$accounts['ACC_PAYROLL']]));
    }

    public function testPresetOffersMarketplacePartiesByInn(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $sales = $this->category($company, 'Выручка', PaymentPlanType::INFLOW, 'OP_IN_CUSTOMERS');
        $ozon = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($this->managed($company))->withName('Интернет Решения')->withInn('7704217370')->build();
        $buyer = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($this->managed($company))->withName('Покупатель')->withInn('7700000000')->build();
        $this->em()->persist($ozon);
        $this->em()->persist($buyer);
        $this->em()->flush();
        $key = 'party:'.$ozon->getId().':in:'.$sales->getId();
        $offer = ['key' => $key, 'name' => 'Выручка · Интернет Решения', 'accountId' => $accounts['ACC_AR_OZON']];
        self::assertSame([$offer], $this->ok($client, 'GET', self::CASH.'/rules')['parties']);

        $changes = [['key' => $key, 'accountId' => $accounts['ACC_AR_OZON']]];
        $preview = $this->ok($client, 'POST', self::CASH.'/preset/preview', ['revision' => 0, 'changes' => $changes]);
        $this->ok($client, 'POST', self::CASH.'/preset/apply', ['revision' => 0, 'changes' => $changes, 'digest' => $preview['digest']]);
        self::assertSame([$key => $accounts['ACC_AR_OZON']], $this->savedRules($company));
        self::assertSame([], $this->ok($client, 'GET', self::CASH.'/rules')['parties']);
    }
}
