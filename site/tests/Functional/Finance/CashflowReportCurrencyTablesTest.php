<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Cash\Entity\Accounts\MoneyAccount;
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
 * Отчёт ДДС компании с несколькими валютами: подписанная таблица на каждую валюту с движением
 * или остатком, технические статьи — последним разделом «Переводы и конвертации».
 */
final class CashflowReportCurrencyTablesTest extends WebTestCaseBase
{
    use CashflowPageProps;

    private KernelBrowser $client;
    private Company $company;
    private CashflowCategory $technical;
    private CashflowCategory $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $em = $this->em();

        $owner = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('currency-tables@example.test')->build();
        $this->company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($owner)->build();
        $em->persist($owner);
        $em->persist($this->company);

        // Технический корень стоит первым по sort: без правила раздела он шёл бы выше продаж.
        $this->technical = $this->category('Технические операции', 1)->setFlowKind(CashflowFlowKind::TECHNICAL);
        $this->sales = $this->category('Продажи', 2);

        $this->client->loginUser($owner);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
    }

    public function testEachCurrencyWithDataGetsCaptionedTableRubFirst(): void
    {
        $usd = $this->account('USD');
        $this->account('EUR');
        $rub = $this->account('RUB');
        $this->tx($rub, $this->sales, CashDirection::INFLOW, '1000.00');
        $this->tx($rub, $this->technical, CashDirection::OUTFLOW, '500.00');
        $this->tx($usd, $this->technical, CashDirection::INFLOW, '5.00');
        $this->em()->flush();

        $crawler = $this->report();

        self::assertSame(['RUB', 'USD'], array_column($this->reportProps($crawler)['tables'], 'currency'));
        self::assertStringContainsString('не складываются', $crawler->filter('[data-cashflow-currencies-note]')->text());
    }

    public function testTechnicalCategoriesFormLastSectionBeforeClosingBalance(): void
    {
        $rub = $this->account('RUB');
        $this->tx($rub, $this->sales, CashDirection::INFLOW, '1000.00');
        $this->tx($rub, $this->technical, CashDirection::OUTFLOW, '500.00');
        $this->em()->flush();

        $crawler = $this->report();

        $rows = $this->reportProps($crawler)['tables'][0]['rows'];
        self::assertSame([
            'Сальдо на начало',
            $this->sales->getId(),
            'Переводы и конвертации',
            $this->technical->getId(),
            'Сальдо на конец',
        ], array_map(static fn (array $row): string => $row['id'] ?? $row['label'], $rows));
        // Одна валюта — ни пояснения, ни шапки карточки (её убрали намеренно, #2349).
        self::assertCount(0, $crawler->filter('[data-cashflow-currencies-note]'));
        self::assertSame(['RUB'], array_column($this->reportProps($crawler)['tables'], 'currency'));
    }

    public function testSingleForeignCurrencyTableKeepsItsCaption(): void
    {
        // Рублёвый счёт пуст: остаётся одна таблица, и без подписи доллары читались бы как рубли.
        $this->account('RUB');
        $this->tx($this->account('USD'), $this->sales, CashDirection::INFLOW, '5.00');
        $this->em()->flush();

        $crawler = $this->report();

        self::assertSame(['USD'], array_column($this->reportProps($crawler)['tables'], 'currency'));
        self::assertCount(0, $crawler->filter('[data-cashflow-currencies-note]'));
    }

    private function report(): Crawler
    {
        // Вид «по валютам» задан явно: по умолчанию отчёт компании с иностранной валютой — в рублях.
        $crawler = $this->client->request('GET', '/finance/reports/cashflow', ['from' => '2026-01-01', 'to' => '2026-01-31', 'group' => 'month', 'view' => 'currencies']);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function account(string $currency): MoneyAccount
    {
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($this->company)
            ->withName('Счёт '.$currency)
            ->withCurrency($currency)
            ->build();
        $this->em()->persist($account);

        return $account;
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
