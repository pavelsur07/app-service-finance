<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Экран «Документы ОПиУ»: итог по всей выборке, строки операций документа,
 * пустые состояния и сохранение фильтров в ссылках.
 */
final class DocumentIndexViewTest extends WebTestCaseBase
{
    public function testTotalsStripCoversWholeSelectionAcrossPages(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$income, $expense] = $this->persistCategories($company);

        for ($i = 0; $i < 22; ++$i) {
            $this->persistDocument($company, sprintf('D-%02d', $i), [[$income, '1000.00'], [$expense, '250.50']]);
        }

        $data = $this->requestIndex($client, $user, $company, []);

        self::assertCount(20, $data['items']);
        self::assertSame(22, $data['totals']['documents']);
        self::assertSame(44, $data['totals']['operations']);
        self::assertSame('22000.00', $data['totals']['income']);
        self::assertSame('5511.00', $data['totals']['expense']);
        self::assertSame('16489.00', $data['totals']['result']);
    }

    public function testNegativeResultCarriesMinusSign(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$income, $expense] = $this->persistCategories($company);
        $this->persistDocument($company, 'LOSS', [[$income, '2600.00'], [$expense, '4200.00']]);

        $data = $this->requestIndex($client, $user, $company, []);

        self::assertSame('-1600.00', $data['totals']['result']);
    }

    public function testDocumentWithSeveralOperationsListsEachOperationRow(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$income, $expense] = $this->persistCategories($company);
        $this->persistDocument($company, 'MIXED', [[$income, '61079.35'], [$income, '30000.00'], [$expense, '1820.00'], [null, '5.00']]);
        $this->persistDocument($company, 'SINGLE', [[$expense, '3508.00']]);

        $data = $this->requestIndex($client, $user, $company, []);

        $rows = array_column($data['items'], null, 'number');
        self::assertSame(4, $rows['MIXED']['operationCount']);
        self::assertCount(4, $rows['MIXED']['operations']);
        $uncategorized = array_values(array_filter($rows['MIXED']['operations'], static fn (array $row): bool => null === $row['category']));
        self::assertCount(1, $uncategorized);
        self::assertNull($uncategorized[0]['contribution']);
        // Операция без статьи в итог строки не входит: 91 079,35 − 1 820,00.
        self::assertSame('89259.35', $rows['MIXED']['result']);
        self::assertSame(1, $rows['SINGLE']['operationCount']);
    }

    public function testEmptyCompanyAndFilteredEmptyAreDistinguishable(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();

        $data = $this->requestIndex($client, $user, $company, []);
        self::assertSame([], $data['items']);
        self::assertNull($data['filters']['q']);
        self::assertSame(0, $data['total']);

        $this->persistDocument($company, 'ONLY', []);
        $data = $this->requestIndex($client, $user, $company, ['q' => 'нет-такого']);
        self::assertSame([], $data['items']);
        self::assertSame('нет-такого', $data['filters']['q']);
        self::assertSame(0, $data['totals']['documents']);
    }

    public function testFiltersAreNormalizedAndPaginated(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$income] = $this->persistCategories($company);
        for ($i = 0; $i < 21; ++$i) {
            $this->persistDocument($company, sprintf('IN-%02d', $i), [[$income, '1.00']]);
        }

        $data = $this->requestIndex($client, $user, $company, [
            'direction' => 'income',
            'q' => 'IN-',
            'projectDirection' => 'not-a-uuid',
        ]);

        self::assertSame('income', $data['filters']['direction']);
        self::assertSame('IN-', $data['filters']['q']);
        self::assertNull($data['filters']['projectDirection']);
        self::assertSame(21, $data['total']);
        $next = $this->requestIndex($client, $user, $company, ['direction' => 'income', 'q' => 'IN-', 'page' => '2']);
        self::assertCount(1, $next['items']);
        self::assertSame(2, $next['page']);
        self::assertSame('income', $next['filters']['direction']);
        self::assertSame('IN-', $next['filters']['q']);
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    private function requestIndex(KernelBrowser $client, User $user, Company $company, array $query): array
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $client->request('GET', '/api/finance/documents', $query);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{0: PLCategory, 1: PLCategory}
     */
    private function persistCategories(Company $company): array
    {
        $em = $this->em();
        $result = [];
        foreach ([['Выручка', PLFlow::INCOME], ['Аренда', PLFlow::EXPENSE]] as [$name, $flow]) {
            $category = PLCategoryBuilder::aPLCategory()
                ->withId(Uuid::uuid4()->toString())
                ->forCompany($company)
                ->withName($name.' '.Uuid::uuid4()->toString())
                ->withFlow($flow)
                ->build();
            $em->persist($category);
            $result[] = $category;
        }
        $em->flush();

        return [$result[0], $result[1]];
    }

    /**
     * @param list<array{0: PLCategory|null, 1: string}> $operations
     */
    private function persistDocument(Company $company, string $number, array $operations): Document
    {
        $em = $this->em();
        $document = new Document(Uuid::uuid4()->toString(), $company);
        $document->setNumber($number);
        $document->setDate(new \DateTimeImmutable('2026-10-08'));
        foreach ($operations as [$category, $amount]) {
            $operation = new DocumentOperation();
            $operation->setCategory($category);
            $operation->setAmount($amount);
            $document->addOperation($operation);
            $em->persist($operation);
        }
        $em->persist($document);
        $em->flush();

        return $document;
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function prepareCompanyContext(): array
    {
        $em = $this->em();
        $user = UserBuilder::aUser()->withIndex(random_int(1000, 9999))->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(random_int(1000, 9999))->withOwner($user)->build();
        $em->persist($user);
        $em->persist($company);
        $em->flush();

        return [$user, $company];
    }
}
