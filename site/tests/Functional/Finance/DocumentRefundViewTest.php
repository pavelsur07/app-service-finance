<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Finance\Entity\Document;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLFlow;
use App\Tests\Integration\Finance\DocumentListFixturesTrait;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Возврат поставщика в разделе «Документы ОПиУ»: вычитается из расхода и назван возвратом.
 * Сырой отчёт и «Удалённые» показывают тот же вклад, что регистр, в том числе сторно маркетплейса.
 */
final class DocumentRefundViewTest extends WebTestCaseBase
{
    use DocumentListFixturesTrait;

    private EntityManagerInterface $em;
    private Company $company;
    private KernelBrowser $client;
    private Document $refund;
    private Document $marketplace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->em = $this->em();
        $this->company = $this->persistCompany(82);
        $hosting = $this->persistCategory($this->company, 'Хостинг', PLFlow::EXPENSE);
        $this->persistDocument('PAY', operations: [[$hosting, '5000.00']], currency: 'RUB', date: '2026-11-24');
        $this->refund = $this->persistDocument('BACK', operations: [[$hosting, '1990.00']], currency: 'RUB', date: '2026-11-24', direction: CashDirection::INFLOW);
        $this->marketplace = $this->persistDocument('MP', operations: [[$hosting, '-300.00'], [$hosting, '50.00']], type: DocumentType::MARKETPLACE_PL, currency: 'RUB', date: '2026-11-24', direction: CashDirection::INFLOW);

        $owner = $this->company->getUser();
        self::assertInstanceOf(User::class, $owner);
        $this->client->loginUser($owner);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
        $this->em->clear();
    }

    public function testListsSubtractTheRefund(): void
    {
        // 5 000 − 1 990 + 250 (маркетплейс: 300 − 50 сторно)
        self::assertSame('3260.00', $this->openList('/api/finance/documents')['totals']['expense']);
        $operations = $this->openList('/api/finance/documents/operations');
        self::assertSame('3260.00', $operations['totals']['expense']);
        self::assertContains('-1990.00', array_column($operations['items'], 'expense'));
    }

    public function testListsNameTheRefundAndDoNotOfferToCopyIt(): void
    {
        $documents = $this->openList('/api/finance/documents');
        $refunds = array_values(array_filter($documents['items'], static fn (array $row): bool => $row['refund']));
        self::assertCount(1, $refunds);
        self::assertSame($this->refund->getId(), $refunds[0]['id']);
        self::assertCount(2, array_filter($documents['items'], static fn (array $row): bool => !$row['refund']));
        self::assertFalse($this->openList('/api/finance/documents/'.$this->refund->getId())['actions']['copy']);
        self::assertTrue($this->openList('/api/finance/documents/'.$this->marketplace->getId())['actions']['copy']);

        self::assertCount(1, array_filter($this->openList('/api/finance/documents/operations')['items'], static fn (array $row): bool => $row['refund']));
    }

    public function testDocumentPagesNameTheRefund(): void
    {
        $refund = $this->openList('/api/finance/documents/'.$this->refund->getId());
        self::assertSame([true, 'INFLOW', [true]], [$refund['refund'], $refund['basis']['direction'], array_column($refund['operations'], 'refund')]);
        self::assertSame([false, false], array_column($this->openList('/api/finance/documents/'.$this->marketplace->getId())['operations'], 'refund'));
    }

    public function testRefundCannotBeCopied(): void
    {
        $this->client->request('GET', '/api/finance/documents/'.$this->refund->getId().'/copy');

        self::assertResponseStatusCodeSame(422);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Документ возврата нельзя скопировать', $response['error']['message']);
    }

    public function testExportsMarkTheRefund(): void
    {
        $revenue = $this->persistCategory($this->em->find(Company::class, $this->company->getId()) ?? $this->company, 'Выручка', PLFlow::INCOME);
        $this->persistDocument('SALE-BACK', company: $revenue->getCompany(), operations: [[$revenue, '100.00']], currency: 'RUB', date: '2026-11-24', direction: CashDirection::OUTFLOW);

        $this->open('/documents/operations/export.json');
        /** @var array{operations: list<array{amount: string, refund: bool}>} $export */
        $export = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $refunds = array_column(array_filter($export['operations'], static fn (array $row): bool => $row['refund']), 'amount');
        sort($refunds);
        self::assertSame(['100.00', '1990.00'], $refunds, 'Сторно маркетплейса с основанием ДДС — не возврат.');

        $this->open('/documents/'.$this->refund->getId().'/json');
        /** @var array{operations: list<array{refund: bool}>} $document */
        $document = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertTrue($document['operations'][0]['refund']);
    }

    public function testRawReportAndDeletedListUseTheRegisterSign(): void
    {
        $raw = self::text($this->open('/finance/reports/pl-raw?from=2026-11-01&to=2026-11-30')->filter('table')->first());
        self::assertStringContainsString('5000.00 −5 000,00', $raw);
        self::assertStringContainsString('1990.00 1 990,00', $raw);
        self::assertStringContainsString('-300.00 −300,00', $raw);
        self::assertStringContainsString('50.00 50,00', $raw);

        $this->em->getConnection()->executeStatement('UPDATE documents SET deleted_at = NOW() WHERE company_id = ?', [$this->company->getId()]);
        $totals = array_column($this->openList('/api/finance/documents/deleted')['items'], 'result');
        sort($totals, \SORT_NUMERIC);
        self::assertSame(['-5000.00', '-250.00', '1990.00'], $totals);
    }

    /** @return array<string, mixed> */
    private function openList(string $url): array
    {
        $this->open($url);

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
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
}
