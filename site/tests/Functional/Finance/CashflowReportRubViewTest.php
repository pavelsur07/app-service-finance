<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Accounts\MoneyAccountDailyBalance;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashflowFlowKind;
use App\Company\Entity\Company;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Страница отчёта ДДС в рублях по курсу ЦБ РФ: одна таблица, строка курсовой разницы, остатки
 * счетов и контроль; переключатель «В рублях / По валютам»; откат, когда курса нет.
 *
 * Январь 2026: рублёвый счёт 1 000 ₽, долларовая карта 100 $; курс доллара 80 → 82 (12.01) → 85 (31.01).
 */
final class CashflowReportRubViewTest extends WebTestCaseBase
{
    private KernelBrowser $client;
    private Company $company;
    private CashflowCategory $technical;
    private CashflowCategory $sales;
    private MoneyAccount $rub;
    private MoneyAccount $usd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $em = $this->em();

        $owner = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('cashflow-rub-view@example.test')->build();
        $this->company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($owner)->build();
        $em->persist($owner);
        $em->persist($this->company);

        $this->technical = $this->category('Технические операции', 1)->setFlowKind(CashflowFlowKind::TECHNICAL);
        $this->sales = $this->category('Продажи', 2);
        $this->rub = $this->account('Расчётный', 'RUB', '1000.00');
        $this->usd = $this->account('Карта', 'USD', '100.00');

        $this->client->loginUser($owner);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
    }

    public function testReportInRublesIsOneTableWithFxDifferenceAccountBalancesAndControl(): void
    {
        $this->usdRates();
        $this->tx($this->usd, $this->sales, CashDirection::INFLOW, '10.00');
        $this->tx($this->rub, $this->sales, CashDirection::OUTFLOW, '200.00');
        $this->registerClosing($this->rub, '800.00');
        $this->registerClosing($this->usd, '110.00');
        $this->em()->flush();

        $crawler = $this->report();

        self::assertSame(['RUB'], $crawler->filter('[data-cashflow-currency]')->each(static fn (Crawler $card): string => (string) $card->attr('data-cashflow-currency')));
        self::assertCount(0, $crawler->filter('[data-cashflow-currencies-note]'));
        self::assertStringContainsString('по курсу ЦБ РФ', $crawler->filter('[data-cashflow-rub-note]')->text());
        // 1 000 + 100 $ × 80; 10 $ × 82 − 200; 800 + 110 $ × 85; курсовая разница 10 150 − 9 000 − 620.
        self::assertSame([
            'Сальдо на начало' => '9000,00',
            'Продажи' => '620,00',
            'Переводы и конвертации' => '',
            'Технические операции' => '0,00',
            'Курсовая разница' => '530,00',
            'Сальдо на конец' => '10150,00',
        ], $this->tableRows($crawler));
        self::assertCount(1, $crawler->filter('[data-cashflow-report] tr[data-cf-fx-difference]'));

        // Ссылка ячейки ведёт в операции всех валют: в рублёвой сумме статьи есть и доллары.
        $drill = (string) $crawler->filter('[data-cashflow-report] a[data-cf-drill]')->first()->attr('href');
        self::assertStringContainsString('categoryId='.$this->sales->getId(), $drill);
        self::assertStringNotContainsString('currency=', $drill);

        $accounts = $crawler->filter('[data-cashflow-accounts] tbody tr')->each(fn (Crawler $row): array => $row->filter('td')->each(fn (Crawler $cell): string => $this->compact($cell->text())));
        self::assertSame([
            ['Расчётный', 'RUB', '800,00', '1', '800,00'],
            // У курса видна дата: если загрузка курсов встанет, устаревший курс не останется незамеченным.
            ['Карта', 'USD', '110,00$', '85от31.01.2026', '9350,00'],
        ], $accounts);
        self::assertSame('10150,00', $this->compact($crawler->filter('[data-cashflow-accounts-total]')->text()));
        self::assertCount(1, $crawler->filter('[data-cashflow-control-ok]'));
        self::assertCount(0, $crawler->filter('[data-cashflow-control-transfers], [data-cashflow-control-discrepancy], [data-cashflow-rub-unavailable]'));

        self::assertSame('rub', $crawler->filter('#cashflow-filter-form input[name="view"]')->attr('value'));
        self::assertSame(['В рублях'], $crawler->filter('[data-pl-set="view"].is-active')->each(static fn (Crawler $button): string => trim($button->text())));
    }

    public function testCurrenciesViewKeepsATablePerCurrencyAndOffersTheSwitch(): void
    {
        $this->usdRates();
        $this->tx($this->usd, $this->sales, CashDirection::INFLOW, '10.00');
        $this->em()->flush();

        $crawler = $this->report(['view' => 'currencies']);

        self::assertSame(['RUB', 'USD'], $crawler->filter('[data-cashflow-currency]')->each(static fn (Crawler $card): string => (string) $card->attr('data-cashflow-currency')));
        self::assertCount(1, $crawler->filter('[data-cashflow-currencies-note]'));
        self::assertCount(0, $crawler->filter('[data-cashflow-rub-note], [data-cf-fx-difference], [data-cashflow-accounts], [data-cashflow-rub-unavailable]'));
        self::assertStringContainsString('currency=USD', (string) $crawler->filter('[data-cashflow-currency="USD"] a[data-cf-drill]')->attr('href'));
        self::assertSame('currencies', $crawler->filter('#cashflow-filter-form input[name="view"]')->attr('value'));
        self::assertSame(['По валютам'], $crawler->filter('[data-pl-set="view"].is-active')->each(static fn (Crawler $button): string => trim($button->text())));
    }

    public function testWithoutRateReportStaysPerCurrencyAndSaysWhy(): void
    {
        $this->tx($this->usd, $this->sales, CashDirection::INFLOW, '10.00');
        $this->em()->flush();

        $crawler = $this->report();

        $reason = $crawler->filter('[data-cashflow-rub-unavailable]')->text();
        self::assertStringContainsString('USD', $reason);
        self::assertStringContainsString('12.01.2026', $reason);
        self::assertSame(['RUB', 'USD'], $crawler->filter('[data-cashflow-currency]')->each(static fn (Crawler $card): string => (string) $card->attr('data-cashflow-currency')));
        self::assertCount(0, $crawler->filter('[data-cashflow-rub-note], [data-cf-fx-difference], [data-cashflow-accounts]'));
        // Выбор «в рублях» не теряется: отчёт пересчитается, как только курс появится.
        self::assertSame('rub', $crawler->filter('#cashflow-filter-form input[name="view"]')->attr('value'));
    }

    public function testUnbalancedConversionAndOperationsOutsideCategoriesAreSpelledOutOnThePage(): void
    {
        $this->usdRates();
        // Конвертация двумя обычными операциями: 8 300 ₽ за 100 $ при курсе ЦБ 82.
        $this->tx($this->rub, $this->technical, CashDirection::OUTFLOW, '8300.00');
        $this->tx($this->usd, $this->technical, CashDirection::INFLOW, '100.00');
        // Регистра остатков нет: остатки счетов остались входящими и с расчётным сальдо не сходятся.
        $this->em()->flush();

        $crawler = $this->report();

        self::assertStringContainsString('100,00', $this->compact($crawler->filter('[data-cashflow-control-transfers]')->text()));
        self::assertCount(1, $crawler->filter('[data-cashflow-control-discrepancy]'));
        self::assertCount(0, $crawler->filter('[data-cashflow-control-ok]'));
    }

    public function testChosenCurrenciesViewSurvivesAPeriodWithoutForeignCurrencyAndTheFilterReset(): void
    {
        $this->usd->setOpeningBalance('0.00');
        $this->tx($this->rub, $this->sales, CashDirection::INFLOW, '500.00');
        $this->em()->flush();

        // В периоде нет валюты — переключателя нет, но выбор «по валютам» едет дальше: в форме и в сбросе фильтров.
        $crawler = $this->report(['view' => 'currencies', 'projectFiltersPresent' => '1']);

        self::assertCount(0, $crawler->filter('[data-pl-set="view"]'));
        self::assertSame('currencies', $crawler->filter('#cashflow-filter-form input[name="view"]')->attr('value'));
        self::assertStringContainsString('view=currencies', (string) $crawler->filter('a.pl-preview-reset')->attr('href'));
    }

    public function testFilterResetKeepsTheChosenViewAndTheDefaultOneNeedsNoParameter(): void
    {
        $this->usdRates();
        $this->tx($this->usd, $this->sales, CashDirection::INFLOW, '10.00');
        $this->em()->flush();

        $byCurrencies = $this->report(['view' => 'currencies', 'projectFiltersPresent' => '1']);
        self::assertStringContainsString('view=currencies', (string) $byCurrencies->filter('a.pl-preview-reset')->attr('href'));

        $inRubles = $this->report(['projectFiltersPresent' => '1']);
        self::assertStringNotContainsString('view=', (string) $inRubles->filter('a.pl-preview-reset')->attr('href'));
    }

    public function testRubleOnlyCompanyPageHasNoSwitchAndNoRubleBlocks(): void
    {
        $this->usd->setOpeningBalance('0.00');
        $this->tx($this->rub, $this->sales, CashDirection::INFLOW, '500.00');
        $this->em()->flush();

        $crawler = $this->report();

        self::assertCount(0, $crawler->filter('[data-pl-set="view"], #cashflow-filter-form input[name="view"]'));
        self::assertCount(0, $crawler->filter('[data-cashflow-rub-note], [data-cf-fx-difference], [data-cashflow-accounts], [data-cashflow-rub-unavailable]'));
        self::assertSame(['RUB'], $crawler->filter('[data-cashflow-currency]')->each(static fn (Crawler $card): string => (string) $card->attr('data-cashflow-currency')));
    }

    /**
     * @param array<string, string> $query
     */
    private function report(array $query = []): Crawler
    {
        $crawler = $this->client->request('GET', '/finance/reports/cashflow', ['from' => '2026-01-01', 'to' => '2026-01-31', 'group' => 'month'] + $query);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * @return array<string, string> название строки → сумма единственного периода
     */
    private function tableRows(Crawler $crawler): array
    {
        $rows = [];
        $crawler->filter('[data-cashflow-report] tbody tr')->each(function (Crawler $row) use (&$rows): void {
            $cells = $row->filter('td');
            $rows[trim($cells->eq(0)->text())] = $this->compact($cells->eq(1)->text());
        });

        return $rows;
    }

    /** Сумма без разделителей разрядов: «9 000,00» → «9000,00». */
    private function compact(string $text): string
    {
        return (string) preg_replace('/[\s\x{00A0}\x{202F}\x{2009}]+/u', '', $text);
    }

    private function usdRates(): void
    {
        foreach (['2025-12-31' => '80', '2026-01-12' => '82', '2026-01-31' => '85'] as $date => $rate) {
            $this->em()->getConnection()->insert('fx_rate', ['currency' => 'USD', 'rate_date' => $date, 'rate' => $rate]);
        }
    }

    private function account(string $name, string $currency, string $openingBalance): MoneyAccount
    {
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($this->company)
            ->withName($name)
            ->withCurrency($currency)
            ->build();
        $account->setOpeningBalance($openingBalance);
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2025-12-01'));
        $this->em()->persist($account);

        return $account;
    }

    /** Строка регистра остатков за день операций: с неё берётся остаток счёта на конец отчёта. */
    private function registerClosing(MoneyAccount $account, string $closing): void
    {
        $this->em()->persist(new MoneyAccountDailyBalance(
            Uuid::uuid4()->toString(),
            $this->company,
            $account,
            new \DateTimeImmutable('2026-01-12'),
            $account->getOpeningBalance(),
            '0',
            '0',
            $closing,
            $account->getCurrency(),
        ));
    }

    private function category(string $name, int $sort): CashflowCategory
    {
        $category = CashflowCategoryBuilder::aCashflowCategory()
            ->withId(Uuid::uuid4()->toString())
            ->withCompany($this->company)
            ->withName($name)
            ->build();
        $category->setSort($sort);
        $this->em()->persist($category);

        return $category;
    }

    private function tx(MoneyAccount $account, CashflowCategory $category, CashDirection $direction, string $amount): void
    {
        $this->em()->persist(CashTransactionBuilder::aCashTransaction()
            ->forCompany($this->company)
            ->withMoneyAccount($account)
            ->withCurrency($account->getCurrency())
            ->withCashflowCategory($category)
            ->withDirection($direction)
            ->withAmount($amount)
            ->withOccurredAt(new \DateTimeImmutable('2026-01-12'))
            ->build());
    }
}
