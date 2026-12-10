<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Infrastructure\Export\CashTransactionXlsxExporter;
use App\Company\Entity\Company;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\ORM\EntityManagerInterface;
use OpenSpout\Reader\XLSX\Reader;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class CashTransactionExportControllerTest extends WebTestCaseBase
{
    private const PERIOD_URL = '/finance/cash-transactions/export?dateFrom=2026-01-01&dateTo=2026-01-31';

    /**
     * Экран отдаёт 20 записей на страницу — экспорт обязан отдать весь период целиком.
     */
    public function testExportsAllRowsInPeriodBeyondFirstPage(): void
    {
        $client = static::createClient();
        $em = $this->em();

        $owner = UserBuilder::aUser()->withEmail('cash-export@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $em->persist($owner);
        $em->persist($company);

        $account = MoneyAccountBuilder::aMoneyAccount()
            ->forCompany($company)
            ->withName('Расчётный счёт')
            ->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()
            ->withCompany($company)
            ->withName('Аренда')
            ->build();
        $counterparty = CounterpartyBuilder::aCounterparty()
            ->withCompany($company)
            ->withName('ООО «Ромашка»')
            ->build();
        $em->persist($account);
        $em->persist($category);
        $em->persist($counterparty);

        for ($i = 1; $i <= 25; ++$i) {
            $tx = CashTransactionBuilder::aCashTransaction()
                ->forCompany($company)
                ->withMoneyAccount($account)
                ->withCashflowCategory($category)
                ->withDirection(CashDirection::OUTFLOW)
                ->withAmount('100.50')
                ->build();
            $tx->setOccurredAt(new \DateTimeImmutable(sprintf('2026-01-%02d', $i)));
            $tx->setCounterparty($counterparty);
            $tx->setDescription(sprintf('Операция %d', $i));
            $em->persist($tx);
        }

        $outsidePeriod = CashTransactionBuilder::aCashTransaction()
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->build();
        $outsidePeriod->setOccurredAt(new \DateTimeImmutable('2026-02-05'));
        $outsidePeriod->setDescription('Вне периода');
        $em->persist($outsidePeriod);

        $em->flush();

        $this->authenticate($client, $owner, $company);
        $client->request('GET', self::PERIOD_URL);

        self::assertResponseIsSuccessful();

        $headers = $client->getResponse()->headers;
        self::assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $headers->get('Content-Type'),
        );
        $disposition = (string) $headers->get('Content-Disposition');
        self::assertStringStartsWith('attachment', $disposition);
        self::assertStringContainsString('cash-transactions_2026-01-01_2026-01-31.xlsx', $disposition);

        $rows = $this->readXlsxRows((string) $client->getInternalResponse()->getContent());

        self::assertSame(CashTransactionXlsxExporter::HEADERS, $rows[0]);
        self::assertCount(26, $rows, 'Ожидаем шапку и все 25 строк периода, а не одну страницу в 20 записей');

        $dataRows = \array_slice($rows, 1);
        $descriptions = array_column($dataRows, 4);
        self::assertNotContains('Вне периода', $descriptions);
        self::assertContains('Операция 1', $descriptions);
        self::assertContains('Операция 25', $descriptions);

        $firstRow = $dataRows[0];
        self::assertSame('Расчётный счёт', $firstRow[1]);
        self::assertSame(-100.5, $firstRow[2], 'Расход выгружается со знаком минус');
        self::assertSame('Аренда', $firstRow[3]);
        self::assertSame('', (string) $firstRow[6]);
        self::assertSame('Аренда', $firstRow[7]);
        self::assertSame('ООО «Ромашка»', $firstRow[5]);
    }

    public function testExportsDistinctCategoryPathsForSplitRows(): void
    {
        $client = static::createClient();
        $em = $this->em();
        $owner = UserBuilder::aUser()->withEmail('cash-path@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $builder = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company);
        $root = $builder->withIndex(1)->withName('Расходы')->build();
        $shop = $builder->withIndex(2)->withName('Шоурум')->build()->setParent($root);
        $admin = $builder->withIndex(3)->withName('Административные расходы')->build()->setParent($root);
        $shopOther = $builder->withIndex(4)->withName('Прочие расходы')->build()->setParent($shop);
        $adminOther = $builder->withIndex(5)->withName('Прочие расходы')->build()->setParent($admin);
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)
            ->withAmount('30.00')->withOccurredAt(new \DateTimeImmutable('2026-01-15'))->build();
        $tx->replaceSplits([
            new CashTransactionSplit($tx, $shopOther, '10.00', CashTransactionSplitSource::MANUAL),
            new CashTransactionSplit($tx, $adminOther, '20.00', CashTransactionSplitSource::MANUAL),
        ]);
        foreach ([$owner, $company, $account, $root, $shop, $admin, $shopOther, $adminOther, $tx] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $this->authenticate($client, $owner, $company);

        $client->request('GET', self::PERIOD_URL);
        self::assertResponseIsSuccessful();
        $rows = $this->readXlsxRows((string) $client->getInternalResponse()->getContent());
        self::assertSame(['Родительская категория', 'Полный путь категории'], \array_slice($rows[0], 6));
        self::assertCount(3, $rows);
        $byParent = array_column(\array_slice($rows, 1), null, 6);
        self::assertSame('Прочие расходы', $byParent['Шоурум'][3]);
        self::assertSame(-10.0, (float) $byParent['Шоурум'][2]);
        self::assertSame('Расходы → Шоурум → Прочие расходы', $byParent['Шоурум'][7]);
        self::assertSame(-20.0, (float) $byParent['Административные расходы'][2]);
        self::assertSame('Расходы → Административные расходы → Прочие расходы', $byParent['Административные расходы'][7]);

        $client->request('GET', self::PERIOD_URL.'&categoryId='.$shopOther->getId());
        self::assertResponseIsSuccessful();
        $filtered = $this->readXlsxRows((string) $client->getInternalResponse()->getContent());
        self::assertCount(2, $filtered);
        self::assertSame($byParent['Шоурум'][7], $filtered[1][7]);
    }

    public function testExportExcludesOtherCompanyTransactions(): void
    {
        $client = static::createClient();
        $em = $this->em();

        $owner = UserBuilder::aUser()->withEmail('cash-export-own@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $em->persist($owner);
        $em->persist($company);

        $otherOwner = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail('cash-export-other@example.test')
            ->build();
        $otherCompany = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($otherOwner)
            ->build();
        $em->persist($otherOwner);
        $em->persist($otherCompany);

        $foreignParent = CashflowCategoryBuilder::aCashflowCategory()
            ->withCompany($otherCompany)->withName('Чужая группа')->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withIndex(1)
            ->withCompany($company)->withName('Своя статья')->build()->setParent($foreignParent);
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)
            ->withOccurredAt(new \DateTimeImmutable('2026-01-15'))->withCashflowCategory($category)->build();
        $tx->setDescription('Своя операция');
        foreach ([$foreignParent, $category, $account, $tx] as $entity) {
            $em->persist($entity);
        }
        $this->persistTransaction($em, $otherCompany, 'Чужая операция');

        $em->flush();

        $this->authenticate($client, $owner, $company);
        $client->request('GET', self::PERIOD_URL);

        self::assertResponseIsSuccessful();

        $rows = $this->readXlsxRows((string) $client->getInternalResponse()->getContent());
        $descriptions = array_column(\array_slice($rows, 1), 4);

        self::assertSame(['Своя операция'], $descriptions);
        self::assertSame('Своя статья', $rows[1][3]);
        self::assertSame('', (string) $rows[1][6]);
        self::assertSame('Своя статья', $rows[1][7]);
    }

    public function testExportAppliesCurrencyFilter(): void
    {
        $client = static::createClient();
        $em = $this->em();

        $owner = UserBuilder::aUser()->withEmail('cash-export-currency@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $rubAccount = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->withName('RUB account')
            ->withCurrency('RUB')
            ->build();
        $usdAccount = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->withName('USD account')
            ->withCurrency('USD')
            ->build();

        $em->persist($owner);
        $em->persist($company);
        $em->persist($rubAccount);
        $em->persist($usdAccount);
        foreach ([[$rubAccount, 'RUB export row'], [$usdAccount, 'USD export row']] as [$account, $description]) {
            $transaction = new CashTransaction(
                Uuid::uuid4()->toString(),
                $company,
                $account,
                CashDirection::OUTFLOW,
                '10.00',
                $account->getCurrency(),
                new \DateTimeImmutable('2026-01-15'),
            );
            $transaction->setDescription($description);
            $em->persist($transaction);
        }
        $em->flush();

        $this->authenticate($client, $owner, $company);
        $client->request('GET', self::PERIOD_URL.'&currency=USD');

        self::assertResponseIsSuccessful();
        $rows = $this->readXlsxRows((string) $client->getInternalResponse()->getContent());
        self::assertCount(2, $rows);
        self::assertSame('USD account', $rows[1][1]);
        self::assertSame('USD export row', $rows[1][4]);
        self::assertSame('', (string) $rows[1][6]);
        self::assertSame('Без категории', $rows[1][7]);
    }

    public function testMalformedPeriodRedirectsInsteadOfBreakingTheDownload(): void
    {
        $client = static::createClient();
        $em = $this->em();

        $owner = UserBuilder::aUser()->withEmail('cash-export-bad-date@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $em->persist($owner);
        $em->persist($company);
        $em->flush();

        $this->authenticate($client, $owner, $company);
        $client->request('GET', '/finance/cash-transactions/export?dateFrom=не-дата&dateTo=2026-01-31');

        self::assertResponseRedirects('/finance/cash-transactions/');
    }

    public function testUnsupportedCurrencyRedirectsInsteadOfExporting(): void
    {
        $client = static::createClient();
        $em = $this->em();

        $owner = UserBuilder::aUser()->withEmail('cash-export-bad-currency@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $em->persist($owner);
        $em->persist($company);
        $em->flush();

        $this->authenticate($client, $owner, $company);
        $client->request('GET', self::PERIOD_URL.'&currency=BTC');

        self::assertResponseRedirects('/finance/cash-transactions/');
    }

    public function testIndexPageRendersExportLinkWithCurrentFilters(): void
    {
        $client = static::createClient();
        $em = $this->em();

        $owner = UserBuilder::aUser()->withEmail('cash-export-link@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $em->persist($owner);
        $em->persist($company);
        $em->flush();

        $this->authenticate($client, $owner, $company);
        $crawler = $client->request('GET', '/finance/cash-transactions/?dateFrom=2026-01-01&dateTo=2026-01-31');

        self::assertResponseIsSuccessful();

        $href = $crawler->filter('[data-testid="btn-export-xls"]')->attr('href');
        self::assertNotNull($href);
        self::assertStringStartsWith('/finance/cash-transactions/export', $href);
        self::assertStringContainsString('dateFrom=2026-01-01', $href);
        self::assertStringContainsString('dateTo=2026-01-31', $href);
    }

    /**
     * Назначение платежа приходит из банковской выписки и может начинаться с «=».
     * В файле это должна быть строковая ячейка, а не формула. Проверка по XML листа:
     * OpenSpout Reader сам превращает строку на «=» в FormulaCell и разницы не покажет.
     */
    public function testDescriptionStartingWithEqualsIsExportedAsText(): void
    {
        $client = static::createClient();
        $em = $this->em();

        $owner = UserBuilder::aUser()->withEmail('cash-export-formula@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $em->persist($owner);
        $em->persist($company);
        $this->persistTransaction($em, $company, '=HYPERLINK("https://example.test","счёт")');
        $em->flush();

        $this->authenticate($client, $owner, $company);
        $client->request('GET', self::PERIOD_URL);
        self::assertResponseIsSuccessful();

        $path = tempnam(sys_get_temp_dir(), 'cash_tx_export_formula_');
        self::assertNotFalse($path);
        file_put_contents($path, (string) $client->getInternalResponse()->getContent());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $shared = (string) $zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        unlink($path);

        self::assertStringNotContainsString('<f>', $sheet);
        self::assertStringContainsString('HYPERLINK', $sheet.$shared);
    }

    private function persistTransaction(EntityManagerInterface $em, Company $company, string $description): void
    {
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->build();
        $em->persist($account);

        $tx = CashTransactionBuilder::aCashTransaction()
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->build();
        $tx->setOccurredAt(new \DateTimeImmutable('2026-01-15'));
        $tx->setDescription($description);
        $em->persist($tx);
    }

    private function authenticate(KernelBrowser $client, object $owner, Company $company): void
    {
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }

    /**
     * @return list<list<mixed>> первая строка — шапка
     */
    private function readXlsxRows(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'cash_tx_export_test_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);

        $reader = new Reader();
        $reader->open($path);

        try {
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map(
                        static fn ($cell) => $cell->getValue(),
                        $row->getCells(),
                    );
                }

                break; // только первый лист
            }
        } finally {
            $reader->close();
            unlink($path);
        }

        return $rows;
    }
}
