<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Finance\Entity\Document;
use App\Finance\Enum\PLFlow;
use App\Tests\Integration\Finance\DocumentListFixturesTrait;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Раздел «Документы ОПиУ» для документа, оплаченного в долларах: суммы — в рублях по курсу ЦБ
 * на дату оплаты, исходная сумма и курс видны рядом; выгрузки несут обе суммы.
 */
final class DocumentForeignCurrencyViewTest extends WebTestCaseBase
{
    use DocumentListFixturesTrait;

    private EntityManagerInterface $em;
    private Company $company;
    private KernelBrowser $client;
    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->em = $this->em();
        $this->company = $this->persistCompany(81);
        $category = $this->persistCategory($this->company, 'Подписки', PLFlow::EXPENSE);
        $this->em->getConnection()->insert('fx_rate', ['currency' => 'USD', 'rate_date' => '2026-11-14', 'rate' => '82.5143']);
        $this->document = $this->persistDocument('USD-1', operations: [[$category, '100.00'], [null, '7.00']], currency: 'USD', date: '2026-11-20', paidOn: '2026-11-15');
        $this->persistDocument('RUB-1', operations: [[$category, '10.00']], date: '2026-11-20');

        $owner = $this->company->getUser();
        self::assertInstanceOf(User::class, $owner);
        $this->client->loginUser($owner);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
        $this->em->clear();
    }

    public function testDocumentsListShowsRublesRateAndRubleTotal(): void
    {
        $this->open('/api/finance/documents');
        $page = self::decode($this->client);
        self::assertSame('8261.43', $page['totals']['expense']);
        self::assertContains('USD', array_column($page['totals']['others'], 'currency'));
        $row = array_column($page['items'], null, 'id')[$this->document->getId()];
        self::assertSame(['currency' => 'USD', 'amount' => '-100.00', 'rate' => '82.51430000'], $row['foreign']);
        self::assertSame('-8251.43', $row['result']);
        $uncategorized = array_column($row['operations'], null, 'amount')['7.00'];
        self::assertSame('USD', $uncategorized['currency'], 'Операция без статьи остаётся в валюте оплаты.');
        self::assertNull($uncategorized['contribution']);
    }

    public function testOperationsListShowsRublesAndRate(): void
    {
        $this->open('/api/finance/documents/operations');
        $page = self::decode($this->client);
        self::assertSame('8261.43', $page['totals']['expense']);
        $rows = array_column($page['items'], null, 'rawAmount');
        self::assertSame(['currency' => 'USD', 'amount' => '100.00', 'rate' => '82.51430000'], $rows['100.00']['foreign']);
        self::assertSame('8251.43', $rows['100.00']['expense']);
        self::assertSame('USD', $rows['7.00']['currency']);
        self::assertNull($rows['7.00']['expense']);
        self::assertNull($rows['7.00']['income']);
    }

    public function testDocumentPagesShowTheRateAndRubleAmount(): void
    {
        $show = $this->open('/documents/'.$this->document->getId());
        self::assertSame('82,5143 ₽ за 1 USD установлен 14.11.2026', self::text($show->filter('[data-fx-rate]')));
        self::assertSame(['8 251,43', '—'], self::sorted($show->filter('[data-rub-amount]')->each(static fn (Crawler $cell): string => self::text($cell))), 'Операция без статьи в ОПиУ не входит.');

        $edit = $this->open('/documents/'.$this->document->getId().'/edit');
        self::assertSame('82,5143 ₽ за 1 USD установлен 14.11.2026', self::text($edit->filter('[data-fx-rate]')));
        self::assertSame('82 514,30 ₽', self::text($edit->filter('[data-fx-rub]')));
    }

    public function testExportsCarryCurrencyAndRubleAmount(): void
    {
        $this->open('/documents/operations/export.json');
        $rows = array_column(self::decode($this->client)['operations'], null, 'amount');
        self::assertSame(['USD', '8251.43'], [$rows['100.00']['currency'], $rows['100.00']['amount_rub']]);
        self::assertSame(['RUB', '10.00'], [$rows['10.00']['currency'], $rows['10.00']['amount_rub']]);

        $this->open('/documents/'.$this->document->getId().'/json');
        $payload = self::decode($this->client);
        self::assertSame('USD', $payload['currency']);
        self::assertContains('8251.43', array_column($payload['operations'], 'amountRub'));
    }

    public function testDeletedListAndRawReportAreInRubles(): void
    {
        $raw = $this->open('/finance/reports/pl-raw?from=2026-11-01&to=2026-11-30');
        self::assertStringContainsString('−8 251,43', self::text($raw->filter('body')));

        $this->em->getConnection()->executeStatement('UPDATE documents SET deleted_at = NOW() WHERE id = ?', [$this->document->getId()]);
        $this->open('/api/finance/documents/deleted');
        self::assertSame('-8251.43', self::decode($this->client)['items'][0]['result']);
    }

    public function testCopyOfAForeignDocumentIsInRubles(): void
    {
        $page = $this->open('/documents/'.$this->document->getId().'/copy');

        $amounts = array_filter(array_map(static fn (mixed $value): string => \is_string($value) ? str_replace(',', '.', $value) : '', $page->filter('input[name$="[amount]"]')->each(static fn (Crawler $input): ?string => $input->attr('value'))));
        sort($amounts);
        self::assertSame(['577.6', '8251.43'], $amounts);
    }

    public function testMissingRateIsReportedInsteadOfAnError(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM fx_rate');

        $this->open('/api/finance/documents');
        $list = self::decode($this->client);
        self::assertSame('10.00', $list['totals']['expense']);
        self::assertTrue($list['totals']['hasUnconverted']);
        $row = array_column($list['items'], null, 'id')[$this->document->getId()];
        self::assertSame(['currency' => 'USD', 'amount' => '-100.00', 'rate' => null], $row['foreign']);

        $this->client->request('GET', '/documents/'.$this->document->getId().'/copy');
        self::assertResponseRedirects('/documents/'.$this->document->getId());
        self::assertStringContainsString('Нет курса ЦБ РФ для USD на 15.11.2026', $this->client->followRedirect()->filter('body')->text());

        $this->em->getConnection()->executeStatement('UPDATE documents SET deleted_at = NOW() WHERE id = ?', [$this->document->getId()]);
        $this->open('/api/finance/documents/deleted');
        self::assertSame(['currency' => 'USD', 'amount' => '-100.00', 'rate' => null], self::decode($this->client)['items'][0]['foreign']);
    }

    private function open(string $url): Crawler
    {
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $page;
    }

    private static function text(Crawler $node): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $node->text(normalizeWhitespace: false)));
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(KernelBrowser $client): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $payload;
    }
}
