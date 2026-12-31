<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Repository\PLDailyTotalRepository;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Finance\FinanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/** Удаление статьи ОПиУ: суммы переходят в «Без категории», используемая статья остаётся на месте. */
final class PLCategoryDeleteApiTest extends WebTestCaseBase
{
    use FinanceApi;

    private const string URL = '/api/finance/pl-categories/';

    public function testDailyTotalsMergeIntoUncategorizedBucket(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Main');
        $this->em()->persist($project);
        $category = $this->category($company, 'Delete me');
        $this->em()->flush();
        $totals = self::getContainer()->get(PLDailyTotalRepository::class);
        self::assertInstanceOf(PLDailyTotalRepository::class, $totals);
        $companyId = (string) $company->getId();
        $projectId = (string) $project->getId();
        $date = new \DateTimeImmutable('2026-07-18');
        $totals->upsert($companyId, null, $date, $projectId, '10.00', '1.00', false);
        $totals->upsert($companyId, (string) $category->getId(), $date, $projectId, '20.00', '2.00', false);

        $this->ok($client, 'DELETE', self::URL.$category->getId());

        self::assertSame(
            [['pl_category_id' => null, 'amount_income' => '30.00', 'amount_expense' => '3.00']],
            $this->em()->getConnection()->fetchAllAssociative('SELECT pl_category_id, amount_income, amount_expense FROM pl_daily_totals WHERE company_id = ?', [$companyId]),
        );
    }

    /** Документы ссылаются на статью без ON DELETE: отказ с причиной и ссылками, а не 500. */
    public function testCategoryUsedInDocumentsStaysAndLeadsToThem(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $category = $this->category($company, 'Реклама');
        $other = $this->category($company, 'Прочее');
        $this->document($company, $category);
        $deleted = $this->document($company, $category)->markDeleted(null);
        $this->document($company, $other)->markDeleted(null);
        $this->em()->flush();
        $id = (string) $category->getId();

        $error = $this->fails($client, 422, 'domain_rule_violated', 'DELETE', self::URL.$id);
        self::assertStringContainsString('1 операция документов ОПиУ, 1 операция в удалённых документах', $error['message']);
        $card = $this->ok($client, 'GET', self::URL.$id);
        self::assertSame([
            ['href' => '/documents/?category='.$id, 'label' => 'Документы со статьёй'],
            ['href' => '/documents/deleted?category='.$id, 'label' => 'Удалённые документы со статьёй'],
        ], $card['exitLinks']);
        self::assertSame(2, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM document_operations WHERE category_id = ?', [$id]));

        // Удалённые со статьёй — только свой документ, а не документ другой статьи.
        $list = $this->ok($client, 'GET', '/api/finance/documents/deleted?category='.$id);
        self::assertSame([$id, 1], [$list['categoryId'], \count($list['items'])]);
    }

    public function testCategoryLinkedToCashflowCategoryStays(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $category = $this->category($company, 'Аренда');
        $cashflow = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->withName('Аренда офиса')->build();
        $cashflow->setPlCategory($category);
        $this->em()->persist($cashflow);
        $this->em()->flush();

        self::assertStringContainsString('1 связанная статья ДДС', $this->fails($client, 422, 'domain_rule_violated', 'DELETE', self::URL.$category->getId())['message']);
        self::assertStringContainsString('1 связанная статья ДДС', $this->ok($client, 'GET', self::URL.$category->getId())['blockedReason']);
    }

    private function category(Company $company, string $name): PLCategory
    {
        $category = PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName($name)->build();
        $this->em()->persist($category);

        return $category;
    }

    private function document(Company $company, PLCategory $category): Document
    {
        $document = new Document(Uuid::uuid4()->toString(), $company);
        $operation = new DocumentOperation();
        $operation->setAmount('10.00');
        $operation->setCategory($category);
        $document->addOperation($operation);
        $this->em()->persist($document);

        return $document;
    }
}
