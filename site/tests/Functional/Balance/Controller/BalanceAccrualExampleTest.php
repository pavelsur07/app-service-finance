<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Balance\Application\ProcessAccrualAction;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Enum\BusinessProfile;
use App\Finance\Application\Action\EnsureDefaultPLTreeAction;
use App\Finance\Entity\Document;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLDocumentSource;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Integration\Finance\DocumentListFixturesTrait;
use App\Tests\Support\Balance\BalanceCashApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

/** Сквозной пример профиля: правила ставит шаблон, остатки по месяцам сверены с ручным расчётом. */
final class BalanceAccrualExampleTest extends WebTestCaseBase
{
    use BalanceCashApi;
    use DocumentListFixturesTrait;

    private Company $company;
    private EntityManagerInterface $em;

    /**
     * Сентябрь: продажи 300 000 (площадка удержала 60 000), зарплата 100 000, НДС 20 000.
     * Октябрь: получено 200 000, выплачены сентябрьские зарплата и НДС, аренда за ноябрь 50 000 вперёд.
     */
    #[DataProvider('profiles')]
    public function testProfitFollowsTheMonthAndPaymentsCloseSettlements(BusinessProfile $profile, string $sales, string $september, string $october, string $profit, string $november): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $id = (string) $company->getId();
        $this->em = $this->em();
        $this->company = $this->managed($company)->setBusinessProfile($profile);
        $this->em->flush();
        $this->book($company);
        $accounts = $this->chart($company);
        self::getContainer()->get(EnsureDefaultPLTreeAction::class)($id, profile: $profile);

        $marketplace = BusinessProfile::MARKETPLACE === $profile;
        $wb = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($this->company)->withName('РВБ')->withInn('9714053621')->build();
        $this->em->persist($wb);
        $bank = $this->moneyAccount($company);
        $payments = [
            $this->payment($bank, '200000.00', '2026-10-05', $this->category($company, 'Покупатели', PaymentPlanType::INFLOW, 'OP_IN_CUSTOMERS'), $marketplace ? $wb : null, CashDirection::INFLOW),
            $this->payment($bank, '100000.00', '2026-10-10', $this->category($company, 'Зарплата', code: 'OP_OUT_SALARY')),
            $this->payment($bank, '50000.00', '2026-10-15', $this->category($company, 'Аренда', code: 'OP_OUT_RENT')),
            $this->payment($bank, '20000.00', '2026-10-25', $this->category($company, 'НДС', code: 'OP_OUT_TAX_VAT')),
        ];

        $changes = ['money:'.$bank->getId() => $accounts['ACC_MAIN_BANK']];
        $rules = $this->ok($client, 'GET', self::CASH.'/rules');
        foreach ([...$rules['rows'], ...$this->ok($client, 'GET', '/api/balance/accruals')['rules']] as $row) {
            if (null !== $row['suggested']) {
                $changes[$row['key']] = $row['suggested'];
            }
        }
        foreach ($rules['parties'] as $party) {
            $changes[$party['key']] = $party['accountId'];
        }
        $changes = array_map(static fn (string $key, string $account): array => ['key' => $key, 'accountId' => $account], array_keys($changes), $changes);
        $this->ok($client, 'POST', self::CASH.'/automation', ['revision' => 0, 'enabled' => true]);
        $this->ok($client, 'PUT', self::CASH.'/rules', ['revision' => 1, 'changes' => $changes]);
        $this->ok($client, 'POST', '/api/balance/accruals/automation', ['revision' => 2, 'enabled' => true, 'from' => '2026-09']);

        // Запросы клиента сменили EntityManager.
        $this->em = $this->em();
        $this->company = $this->managed($company);
        $sale = $marketplace
            ? $this->accrual([['REV_NOT_SPP', '300000.00'], ['COGS_MP_COMMISSION', '60000.00']], '2026-09-30', PLDocumentSource::MARKETPLACE_WB)
            : $this->accrual([['REV_SALES', '300000.00']], '2026-09-30');
        $salary = $this->accrual([['OVERHEAD_ADMIN_PAYROLL', '100000.00']], '2026-09-30');
        $vat = $this->accrual([['BELOW_EBITDA_VAT', '20000.00']], '2026-09-30');
        $rent = $this->accrual([['OVERHEAD_PROD_RENT', '50000.00']], '2026-11-30');
        foreach ($payments as $payment) {
            $this->em->getConnection()->executeStatement('INSERT INTO balance_cash_sources(company_id,source_id,due) VALUES (?,?,CURRENT_TIMESTAMP) ON CONFLICT DO NOTHING', [$id, $payment->getId()]);
            $this->process($company, $payment);
        }
        $this->post($sale, $salary, $vat, $rent);

        $codes = ['ACC_MAIN_BANK', $sales, 'ACC_PAYROLL', 'ACC_TAX_PAYABLE', 'ACC_SERVICES', 'ACC_RETAINED'];
        $balances = fn (string $date): array => $this->balances($date, $codes);
        self::assertSame(['0', $september, '100000', '20000', '0', $profit], $balances('2026-09-30'));
        self::assertSame(['30000', $october, '0', '0', '-50000', $profit], $balances('2026-10-31'), 'Оплата прибыль не меняет.');
        self::assertSame(['30000', $october, '0', '0', '0', $november], $balances('2026-11-30'));
        self::assertTrue($this->ok($client, 'GET', '/api/balance/accruals/transfer?through=2026-11-30')['matched']);

        $this->em->getConnection()->update('document_operations', ['amount' => '110000.00'], ['document_id' => $salary->getId()]);
        $this->em->getConnection()->update('documents', ['deleted_at' => '2026-12-01'], ['id' => $rent->getId()]);
        $this->post($salary, $rent);
        $edited = bcsub($profit, '10000', 0);
        self::assertSame(['0', $september, '110000', '20000', '0', $edited], $balances('2026-09-30'));
        self::assertSame(['30000', $october, '10000', '0', '-50000', $edited], $balances('2026-11-30'));
        self::assertTrue($this->ok($client, 'GET', '/api/balance/accruals/transfer?through=2026-11-30')['matched']);
    }

    /** @return iterable<string, array{BusinessProfile, string, string, string, string, string}> */
    public static function profiles(): iterable
    {
        yield 'маркетплейсы: площадка должна выплату' => [BusinessProfile::MARKETPLACE, 'ACC_AR_WB', '240000', '40000', '120000', '70000'];
        yield 'базовый: продажа закрывает авансы покупателей' => [BusinessProfile::UNIVERSAL, 'ACC_ADVANCES_RECEIVED', '-300000', '-100000', '180000', '130000'];
    }

    /** @param list<array{string, string}> $lines код статьи и сумма */
    private function accrual(array $lines, string $date, ?PLDocumentSource $source = null): Document
    {
        $project = $this->persistProject($this->company, 'Проект '.Uuid::uuid4()->toString());
        $operations = [];
        foreach ($lines as [$code, $amount]) {
            $category = $this->em->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'code' => $code]);
            self::assertInstanceOf(PLCategory::class, $category);
            $operations[] = [$category, $amount];
        }
        $document = $this->persistDocument($lines[0][0], project: $project, operations: $operations, date: $date);
        if (null !== $source) {
            $document->setSource($source);
            $this->em->flush();
        }

        return $document;
    }

    private function post(Document ...$documents): void
    {
        foreach ($documents as $document) {
            self::getContainer()->get(ProcessAccrualAction::class)((string) $this->company->getId(), (string) $document->getId());
        }
        self::assertSame([], $this->em->getConnection()->fetchFirstColumn('SELECT failure FROM balance_cash_sources WHERE company_id=:id AND failure IS NOT NULL UNION ALL SELECT failure FROM balance_accrual_sources WHERE company_id=:id AND failure IS NOT NULL', ['id' => $this->company->getId()]));
    }

    /**
     * @param list<string> $codes
     *
     * @return list<string> остатки в рублях
     */
    private function balances(string $date, array $codes): array
    {
        $statement = self::getContainer()->get(LedgerQuery::class)->balance((string) $this->company->getId(), $date);
        self::assertSame('0', $statement['difference']);
        $closing = array_column($statement['accounts'], 'closing', 'code');

        return array_map(static fn (string $code): string => bcdiv((string) $closing[$code], '100', 0), $codes);
    }
}
