<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Accounts\MoneyAccountDailyBalance;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Company\Service\ReportApiKeyManager;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLFlow;
use App\Finance\Facts\InMemoryFactsProvider;
use App\Finance\Report\PlReportCalculator;
use App\Finance\Report\PlReportGridBuilder;
use App\Finance\Report\PlReportPeriod;
use App\Finance\Report\PlReportResult;
use App\Report\Cashflow\CashflowReportBuilder;
use App\Report\Cashflow\CashflowReportParams;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyTaxProfileBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * Переменная FX_DIFFERENCE: курсовая разница в ОПиУ — та же сумма, что в отчёте ДДС в рублях.
 */
final class PlReportFxDifferenceTest extends WebTestCaseBase
{
    private KernelBrowser $client;
    private Company $company;
    private MoneyAccount $usd;
    private CashflowCategory $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $em = $this->em();

        $user = UserBuilder::aUser()->asCompanyOwner()->build();
        $this->company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $em->persist($user);
        $em->persist($this->company);

        $this->usd = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid4()->toString())->forCompany($this->company)->withName('Карта USD')->withCurrency('USD')->build();
        $this->usd->setOpeningBalance('100.00');
        $this->usd->setOpeningBalanceDate(new \DateTimeImmutable('2025-12-01'));
        $em->persist($this->usd);
        $this->sales = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid4()->toString())->withCompany($this->company)->withName('Продажи')->build();
        $em->persist($this->sales);

        $em->persist($this->article('EBITDA', 'Операционная прибыль', 10, '0'));
        $em->persist($this->article('FX_DIFF', 'Курсовая разница', 20, 'FX_DIFFERENCE'));
        $em->persist($this->article('NET_PROFIT', 'Чистая прибыль', 30, 'EBITDA+FX_DIFF'));
        $em->flush();

        $this->client->loginUser($user);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
    }

    public function testEqualsTheCashflowReportRowAndQuarterIsTheSumOfMonths(): void
    {
        $this->rates(['2025-12-31' => '80', '2026-01-12' => '82', '2026-01-31' => '85', '2026-02-28' => '78']);
        $this->inflow('10.00', '2026-01-12', closing: '110.00');

        $january = $this->calculate('2026-01-01', '2026-01-31');
        // 110 $ × 85 − 100 $ × 80 − 10 $ × 82.
        self::assertSame(530.0, $this->value($january, 'FX_DIFF'));
        self::assertSame(0.0, $this->value($january, 'EBITDA'));
        self::assertSame(530.0, $this->value($january, 'NET_PROFIT'));
        self::assertSame([], $january->warnings);
        self::assertSame($this->cashflowRow('2026-01-01', '2026-01-31'), 530.0);

        self::assertSame(-770.0, $this->value($this->calculate('2026-02-01', '2026-02-28'), 'FX_DIFF'));
        self::assertSame(-240.0, $this->value($this->calculate('2026-01-01', '2026-03-31'), 'FX_DIFF'));
        // Период не с начала месяца: остаток и курс — на день перед ним.
        self::assertSame($this->cashflowRow('2026-01-12', '2026-02-10'), $this->value($this->calculate('2026-01-12', '2026-02-10'), 'FX_DIFF'));
    }

    public function testProjectAndCenterBreakdownsGetZeroWithAWarning(): void
    {
        $this->rates(['2025-12-31' => '80', '2026-01-31' => '85']);
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $this->company, 'Проект');
        $this->em()->persist($project);
        $this->em()->flush();
        $period = $this->period('2026-01-01', '2026-01-31');
        $calculator = self::getContainer()->get(PlReportCalculator::class);

        foreach ([
            $calculator->calculate($this->company, $period, $project),
            $calculator->calculate($this->company, $period, null, Uuid::uuid4()->toString()),
            // Предпросмотр и бюджет: суммы колонки заданы заранее.
            $calculator->withFacts(new InMemoryFactsProvider([]))->calculate($this->company, $period),
        ] as $result) {
            self::assertSame(0.0, $this->value($result, 'FX_DIFF'));
            self::assertSame(['Курсовая разница (FX_DIFFERENCE) считается по компании в целом: здесь она не учтена, принято 0'], $result->warnings);
        }
    }

    public function testMissingRateIsZeroWithAWarning(): void
    {
        $this->rates(['2026-01-31' => '85']);

        $result = $this->calculate('2026-01-01', '2026-01-31');

        self::assertSame(0.0, $this->value($result, 'FX_DIFF'));
        self::assertSame(['Курсовая разница (FX_DIFFERENCE): нет курса ЦБ USD на 31.12.2025, принято 0'], $result->warnings);

        // В файле ноль без пояснения выглядел бы настоящей суммой.
        $this->client->request('GET', '/finance/report/preview/xlsx', ['from' => '2026-01-01', 'to' => '2026-01-31', 'grouping' => 'month']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('нет курса ЦБ USD на 31.12.2025', $this->xlsxText((string) $this->client->getInternalResponse()->getContent()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function groupings(): iterable
    {
        yield 'дни' => ['day', 'day'];
        yield 'недели' => ['week', 'month'];
        yield 'месяцы' => ['month', 'month'];
        yield 'кварталы' => ['quarter', 'quarter'];
    }

    #[DataProvider('groupings')]
    public function testGridColumnsAddUpToTheCashflowRowOfTheSameRange(string $grouping, string $cashflowGroup): void
    {
        $this->rates(['2025-12-31' => '80', '2026-01-12' => '82', '2026-01-31' => '85', '2026-02-28' => '78']);
        $this->inflow('10.00', '2026-01-12', closing: '110.00');

        $values = $this->gridRow('2026-01-06', '2026-03-31', $grouping);
        $cashflow = $this->cashflowRows('2026-01-06', '2026-03-31', $cashflowGroup);

        self::assertSame(round(array_sum($cashflow), 2), round(array_sum($values), 2));
        if ('week' !== $grouping) {
            // Недели ДДС идут от начала периода, у ОПиУ — календарные: там сходится только итог.
            self::assertSame($cashflow, $values);
        }
    }

    public function testMoneyRowWithTaxRateChangeCountsTheDifferenceOnce(): void
    {
        $this->rates(['2025-12-31' => '80', '2026-01-31' => '85', '2026-02-28' => '78']);
        foreach (['2026-01-01' => '6.00', '2026-02-01' => '15.00'] as $from => $rate) {
            $this->em()->persist(CompanyTaxProfileBuilder::aProfile()->withId(Uuid::uuid7()->toString())->forCompany((string) $this->company->getId())->validFrom($from)->withTaxRate($rate)->build());
        }
        $this->em()->persist($this->article('FX_TAX', 'Налог с разницы', 40, 'FX_DIFFERENCE * TAX_RATE / 100'));
        $this->em()->flush();

        $result = $this->calculate('2026-01-01', '2026-02-28');

        self::assertSame(-200.0, $this->value($result, 'FX_DIFF'));
        // 500 × 6 % − 700 × 15 %.
        self::assertEqualsWithDelta(-75.0, $this->value($result, 'FX_TAX'), 1e-9);
    }

    public function testRubleOnlyCompanyGetsZeroWithoutWarnings(): void
    {
        $this->usd->setOpeningBalance('0.00');
        $this->em()->flush();

        $result = $this->calculate('2026-01-01', '2026-01-31');

        self::assertSame(0.0, $this->value($result, 'FX_DIFF'));
        self::assertSame([], $result->warnings);
    }

    public function testReportPageAndJsonShowTheRow(): void
    {
        $this->rates(['2025-12-31' => '80', '2026-01-31' => '85']);
        $query = ['from' => '2026-01-01', 'to' => '2026-01-31', 'grouping' => 'month'];

        $this->client->request('GET', '/api/public/reports/pl.json', ['token' => self::getContainer()->get(ReportApiKeyManager::class)->createOrRegenerateForCompany($this->company)] + $query);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('FX_DIFF', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/finance/report/preview', $query);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Курсовая разница', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/finance/report/preview/json', $query);
        self::assertResponseIsSuccessful();
        /** @var array{rows: list<array{code: ?string, raw_values: array<string, float|int>}>} $payload */
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $values = array_column($payload['rows'], 'raw_values', 'code');
        self::assertEquals(['20260101_20260131' => 500], $values['FX_DIFF']);
        self::assertEquals(['20260101_20260131' => 500], $values['NET_PROFIT']);
    }

    public function testDailyReportReadsTheCashflowOnceAndOnlyWhenTheFormulaNeedsIt(): void
    {
        $this->rates(['2025-12-31' => '80', '2026-01-31' => '85']);
        self::assertSame(1, $this->rateQueries());

        $article = $this->em()->getRepository(PLCategory::class)->findOneBy(['company' => $this->company->getId(), 'code' => 'FX_DIFF']);
        self::assertInstanceOf(PLCategory::class, $article);
        $article->setFormula('0');
        $this->em()->flush();
        self::assertSame(0, $this->rateQueries());
    }

    /** Сколько раз страница отчёта по дням за месяц читала курсы, то есть строила отчёт ДДС в рублях. */
    private function rateQueries(): int
    {
        $this->client->enableProfiler();
        $this->client->request('GET', '/finance/report/preview', ['from' => '2026-01-01', 'to' => '2026-01-31', 'grouping' => 'day']);
        self::assertResponseIsSuccessful();
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return \count(array_filter(array_merge(...array_values($collector->getQueries())), static fn (array $query): bool => str_contains($query['sql'], 'FROM fx_rate r')));
    }

    private function calculate(string $from, string $to): PlReportResult
    {
        return self::getContainer()->get(PlReportCalculator::class)->calculate($this->company, $this->period($from, $to));
    }

    private function period(string $from, string $to): PlReportPeriod
    {
        return PlReportPeriod::forRange(new \DateTimeImmutable($from), new \DateTimeImmutable($to));
    }

    private function cashflowRow(string $from, string $to): float
    {
        return round(array_sum($this->cashflowRows($from, $to, 'month')), 2);
    }

    /** @return list<float> */
    private function cashflowRows(string $from, string $to, string $group): array
    {
        $report = self::getContainer()->get(CashflowReportBuilder::class)->build(new CashflowReportParams(
            company: $this->company,
            group: $group,
            from: new \DateTimeImmutable($from),
            to: new \DateTimeImmutable($to),
            inRub: true,
        ));

        return $report['rub']['fxDifference'];
    }

    /** @return list<float> */
    private function gridRow(string $from, string $to, string $grouping): array
    {
        $grid = self::getContainer()->get(PlReportGridBuilder::class)->build($this->company, new \DateTimeImmutable($from), new \DateTimeImmutable($to), $grouping);
        self::assertSame([], $grid['warnings']);

        return array_values($grid['rawValues'][array_column($grid['rows'], 'id', 'code')['FX_DIFF']]);
    }

    private function xlsxText(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'pl_fx_');
        file_put_contents($path, $content);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $text = (string) $zip->getFromName('xl/sharedStrings.xml').$zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        return $text;
    }

    private function value(PlReportResult $result, string $code): float
    {
        return array_column($result->rows, 'rawValue', 'code')[$code] ?? self::fail("нет строки $code");
    }

    private function article(string $code, string $name, int $sort, string $formula): PLCategory
    {
        return PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid4()->toString())->forCompany($this->company)->withName($name)
            ->withCode($code)->withFlow(PLFlow::NONE)->withType(PLCategoryType::KPI)->build()
            ->setFormula($formula)->setSortOrder($sort);
    }

    /** @param array<string, string> $rates */
    private function rates(array $rates): void
    {
        foreach ($rates as $date => $rate) {
            $this->em()->getConnection()->insert('fx_rate', ['currency' => 'USD', 'rate_date' => $date, 'rate' => $rate]);
        }
    }

    private function inflow(string $amount, string $date, string $closing): void
    {
        $day = new \DateTimeImmutable($date);
        // Регистр остатков: с него берётся входящий остаток следующего периода.
        $this->em()->persist(new MoneyAccountDailyBalance(Uuid::uuid4()->toString(), $this->company, $this->usd, $day, '100.00', $amount, '0', $closing, 'USD'));
        $this->em()->persist(CashTransactionBuilder::aCashTransaction()->forCompany($this->company)->withMoneyAccount($this->usd)->withCurrency('USD')
            ->withCashflowCategory($this->sales)->withDirection(CashDirection::INFLOW)->withAmount($amount)->withOccurredAt($day)->build());
        $this->em()->flush();
    }
}
