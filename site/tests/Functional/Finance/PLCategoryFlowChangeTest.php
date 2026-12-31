<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Finance\Application\Action\ImportPLCategoryTreeAction;
use App\Finance\Application\Command\ImportPLCategoryTreeCommand;
use App\Finance\Application\DTO\PLCategoryTreeNode;
use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\PLFlow;
use App\Finance\Exception\PLCategoryFlowChangeException;
use App\Finance\Repository\PLDailyTotalRepository;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Доход или расход регистр ОПиУ берёт из «Движения» статьи: смена движения обязана
 * пересчитать дни документов статьи тем же commit.
 */
final class PLCategoryFlowChangeTest extends WebTestCaseBase
{
    public function testDetailComparesSiblingExpensesForSelectedPeriod(): void
    {
        $this->client->jsonRequest('POST', '/pl-categories/assistant/usage', ['from' => '2026-03', 'to' => '2026-03'], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'finance_documents_api')]);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['detail'], array_column($data['issues'], 'kind'));
        self::assertSame('85.1', $data['issues'][0]['share']);
        self::assertStringContainsString('dateFrom=2026-03-01', $data['issues'][0]['url']);
    }

    public function testPreviewShowsOrderChange(): void
    {
        $preview = $this->preview('EXPENSE', ['sortOrder' => '902']);
        self::assertResponseIsSuccessful();
        self::assertContains('Сортировка', $preview['changes']);
    }

    public function testMoveKeepsCombinedResultAndUpdatesSubtotal(): void
    {
        $em = $this->em();
        $company = $em->find(Company::class, $this->company->getId());
        $item = $em->find(PLCategory::class, $this->services->getId());
        self::assertNotNull($company);
        self::assertNotNull($item);
        $group = PLCategoryBuilder::aPLCategory()->forCompany($company)->withType(\App\Finance\Enum\PLCategoryType::SUBTOTAL)->withName('Группа')->withCode('GROUP_A')->build();
        $next = PLCategoryBuilder::aPLCategory()->forCompany($company)->withType(\App\Finance\Enum\PLCategoryType::SUBTOTAL)->withName('Другая')->withCode('GROUP_B')->build();
        $net = PLCategoryBuilder::aPLCategory()->forCompany($company)->withType(\App\Finance\Enum\PLCategoryType::KPI)->withName('Итог')->build()->setFormula('GROUP_A + GROUP_B');
        $item->setParent($group);
        foreach ([$group, $next, $net] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $result = $this->preview('EXPENSE', ['parent' => $next->getId()]);
        self::assertResponseIsSuccessful();
        $diff = array_column($result['rows'], 'delta', 'name');
        self::assertSame('140.00', $diff['Группа']);
        self::assertSame('-140.00', $diff['Другая']);
        self::assertSame('0.00', $diff['Итог']);
        $this->preview('EXPENSE', ['parent' => $this->services->getId()]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testRejectBrokenCode(): void
    {
        $this->preview('EXPENSE', ['code' => 'RENT']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testNewIndicatorPreviewMatchesSavedIndicator(): void
    {
        $fields = ['name' => 'Остаток', 'code' => 'BALANCE_TEST', 'parent' => '', 'type' => 'KPI', 'flow' => 'NONE', 'expenseType' => 'other', 'format' => 'MONEY', 'weightInParent' => '1', 'formula' => 'SERVICES + RENT', 'sortOrder' => '10', 'calcOrder' => ''];
        $token = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'finance_documents_api')];
        $this->client->jsonRequest('POST', '/pl-categories/assistant/impact', ['fields' => $fields, 'from' => '2026-01', 'to' => '2026-03'], $token);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('-702.00', $preview['rows'][0]['after']);
        $this->client->jsonRequest('POST', '/api/finance/pl-categories', ['id' => Uuid::uuid7()->toString(), 'parent' => null, 'sortOrder' => null, 'calcOrder' => null] + $fields, $token);
        self::assertResponseIsSuccessful();
        $check = $this->preview('EXPENSE');
        self::assertSame($preview['rows'][0]['after'], array_column($check['rows'], 'before', 'name')['Остаток']);
    }

    public function testPreviewReversesOnlyTheEditedArticleAndDoesNotSave(): void
    {
        $initial = $this->register();
        $preview = $this->preview('INCOME');
        self::assertResponseIsSuccessful();
        $row = $preview['rows'][0];
        self::assertSame('-140.00', $row['before']);
        self::assertSame('140.00', $row['after']);
        self::assertSame('280.00', $row['delta']);
        self::assertSame($initial, $this->register());
        $this->submitFlow(PLFlow::INCOME);
        self::assertResponseIsSuccessful();
        self::assertSame($row['after'], $this->preview('INCOME')['rows'][0]['before']);
    }

    public function testPreviewRefusesWhenLocked(): void
    {
        $this->lock('2026-02-01');
        $this->preview('INCOME');
        self::assertResponseStatusCodeSame(422);
    }

    /** @param array<string,mixed> $overrides
     * @return array<string,mixed> */
    private function preview(string $flow, array $overrides = []): array
    {
        $fields = ['name' => 'Услуги', 'code' => 'SERVICES', 'parent' => '', 'type' => 'LEAF_INPUT', 'flow' => $flow, 'expenseType' => 'other', 'format' => 'MONEY', 'weightInParent' => '1.0000', 'formula' => '', 'sortOrder' => (string) $this->services->getSortOrder(), 'calcOrder' => ''];
        $this->client->jsonRequest('POST', '/pl-categories/assistant/impact', ['id' => $this->services->getId(), 'fields' => $overrides + $fields, 'from' => '2026-01', 'to' => '2026-03'], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'finance_documents_api')]);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private KernelBrowser $client;
    private Company $company;
    private ProjectDirection $project;
    private PLCategory $services;
    private PLCategory $rent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $em = $this->em();

        $user = UserBuilder::aUser()->asCompanyOwner()->build();
        $this->company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $this->project = new ProjectDirection(Uuid::uuid4()->toString(), $this->company, 'Основной');
        $this->services = $this->article('Услуги', 'SERVICES');
        $this->rent = $this->article('Аренда', 'RENT');
        foreach ([$user, $this->company, $this->project, $this->services, $this->rent] as $entity) {
            $em->persist($entity);
        }
        // Два месяца; во втором дне — ещё и чужая статья.
        $this->document('2026-01-15', [[$this->services, '100.00']]);
        $this->document('2026-03-20', [[$this->services, '40.00'], [$this->rent, '7.00']]);
        $this->document('2026-02-10', [[$this->rent, '5.00']]);
        // Черновик в регистр не входит и закрытым периодом смену не блокирует.
        $this->document('2026-01-10', [[$this->services, '900.00']], DocumentStatus::DRAFT);
        $em->flush();

        self::getContainer()->get(PLRegisterUpdater::class)->recalcRange($this->company, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-03-31'));
        // Метка на строке другой статьи: пересчёт её задевать не должен.
        $em->getConnection()->executeStatement(
            "UPDATE pl_daily_totals SET amount_expense = 555 WHERE company_id = ? AND date = '2026-02-10'",
            [$this->company->getId()],
        );

        $this->client->loginUser($user);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
        $em->clear();
    }

    public function testFormRecalculatesDaysOfTheCategoryDocuments(): void
    {
        self::assertSame([
            '2026-01-15 Услуги 0.00 100.00',
            '2026-02-10 Аренда 0.00 555.00',
            '2026-03-20 Аренда 0.00 7.00',
            '2026-03-20 Услуги 0.00 40.00',
        ], $this->register());

        $this->submitFlow(PLFlow::INCOME);

        self::assertResponseIsSuccessful();
        self::assertSame(PLFlow::INCOME->value, $this->storedFlow());
        self::assertSame([
            '2026-01-15 Услуги 100.00 0.00',
            '2026-02-10 Аренда 0.00 555.00',
            '2026-03-20 Аренда 0.00 7.00',
            '2026-03-20 Услуги 40.00 0.00',
        ], $this->register());
    }

    public function testEditWithoutFlowChangeLeavesTheRegisterAlone(): void
    {
        $this->lock('2026-02-01');
        $this->em()->getConnection()->executeStatement('UPDATE pl_daily_totals SET amount_expense = 1 WHERE company_id = ?', [$this->company->getId()]);

        $this->submitFlow(PLFlow::EXPENSE);

        // Закрытый период правке без смены движения не мешает, регистр не пересчитан.
        self::assertResponseIsSuccessful();
        self::assertContains('2026-03-20 Услуги 0.00 1.00', $this->register());
    }

    public function testDocumentsInClosedPeriodRefuseTheChange(): void
    {
        $this->lock('2026-02-01');
        $before = $this->register();

        $this->submitFlow(PLFlow::INCOME);

        $this->assertRefused('Нельзя сменить движение статьи «Услуги»: по ней есть документы в закрытом периоде (раньше 01.02.2026)');
        self::assertSame(PLFlow::EXPENSE->value, $this->storedFlow());
        self::assertSame($before, $this->register());
    }

    public function testClosedPeriodWithoutDocumentsOfTheCategoryDoesNotInterfere(): void
    {
        // Первый день открытого периода — сам день блокировки.
        $this->lock('2026-01-15');

        $this->submitFlow(PLFlow::INCOME);

        self::assertResponseIsSuccessful();
        self::assertContains('2026-01-15 Услуги 100.00 0.00', $this->register());
    }

    public function testTreeImportRecalculatesToo(): void
    {
        $this->import(PLFlow::INCOME);

        self::assertSame([
            '2026-01-15 Услуги 100.00 0.00',
            '2026-02-10 Аренда 0.00 555.00',
            '2026-03-20 Аренда 0.00 7.00',
            '2026-03-20 Услуги 40.00 0.00',
        ], $this->register());
    }

    public function testTreeImportIsRefusedForClosedPeriod(): void
    {
        // Компания уже загружена, период закрывают параллельно: дата берётся из БД.
        $this->em()->find(Company::class, $this->company->getId());
        $this->lock('2026-02-01');
        $before = $this->register();

        try {
            $this->import(PLFlow::INCOME);
            self::fail('Смена движения статьи с документами в закрытом периоде обязана быть отклонена.');
        } catch (PLCategoryFlowChangeException) {
        }

        self::assertSame(PLFlow::EXPENSE->value, $this->storedFlow());
        self::assertSame($before, $this->register());
    }

    public function testRowsOfOtherCategoriesInTheSameDayStayAsTheyAre(): void
    {
        $connection = $this->em()->getConnection();
        // Дерево загружено, после этого другой запрос сменил движение «Аренды» и пересчитал её строки.
        self::assertInstanceOf(PLCategory::class, $this->em()->find(PLCategory::class, $this->rent->getId()));
        $connection->executeStatement("UPDATE pl_categories SET flow = 'INCOME' WHERE id = ?", [$this->rent->getId()]);
        $connection->executeStatement("UPDATE pl_daily_totals SET amount_income = 7, amount_expense = 0 WHERE pl_category_id = ? AND date = '2026-03-20'", [$this->rent->getId()]);
        // Суммы удалённой статьи: из документов их уже не восстановить.
        self::getContainer()->get(PLDailyTotalRepository::class)->upsert((string) $this->company->getId(), null, new \DateTimeImmutable('2026-03-20'), (string) $this->project->getId(), '30.00', '3.00', false);

        $this->import(PLFlow::INCOME);

        $register = $this->register();
        self::assertContains('2026-03-20 Услуги 40.00 0.00', $register);
        self::assertContains('2026-03-20 Аренда 7.00 0.00', $register);
        self::assertContains('2026-03-20 — 30.00 3.00', $register);
    }

    public function testDocumentSavedAfterParallelFlowChangeTakesTheNewFlow(): void
    {
        // Форма документа загрузила дерево статей, после этого другой запрос сменил движение «Услуг».
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);
        self::assertInstanceOf(PLCategory::class, $this->em()->find(PLCategory::class, $this->services->getId()));
        $this->em()->getConnection()->executeStatement("UPDATE pl_categories SET flow = 'INCOME' WHERE id = ?", [$this->services->getId()]);

        $day = new \DateTimeImmutable('2026-03-20');
        self::getContainer()->get(PLRegisterUpdater::class)->recalcRange($company, $day, $day);

        self::assertContains('2026-03-20 Услуги 40.00 0.00', $this->register());
        self::assertContains('2026-03-20 Аренда 0.00 7.00', $this->register());
    }

    public function testMissingRateRefusesTheChangeWithAMessage(): void
    {
        $em = $this->em();
        $company = $em->find(Company::class, $this->company->getId());
        $services = $em->find(PLCategory::class, $this->services->getId());
        $project = $em->find(ProjectDirection::class, $this->project->getId());
        self::assertInstanceOf(Company::class, $company);
        self::assertInstanceOf(PLCategory::class, $services);
        $usd = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid4()->toString())->forCompany($company)->withName('Карта USD')->withCurrency('USD')->build();
        $payment = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($usd)->withCurrency('USD')
            ->withDirection(CashDirection::OUTFLOW)->withAmount('10.00')->withOccurredAt(new \DateTimeImmutable('2026-03-25'))->build();
        $document = new Document(Uuid::uuid4()->toString(), $company);
        $document->setDate(new \DateTimeImmutable('2026-03-25'));
        $document->setProjectDirection($project);
        $document->setCashTransaction($payment);
        $operation = new DocumentOperation();
        $operation->setAmount('10.00');
        $operation->setCategory($services);
        $document->addOperation($operation);
        foreach ([$usd, $payment, $document] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->clear();
        $before = $this->register();

        $this->submitFlow(PLFlow::INCOME);

        $this->assertRefused('Нет курса ЦБ РФ для USD');
        self::assertSame(PLFlow::EXPENSE->value, $this->storedFlow());
        self::assertSame($before, $this->register());
    }

    private function import(PLFlow $flow): void
    {
        $services = $this->em()->find(PLCategory::class, $this->services->getId());
        self::assertInstanceOf(PLCategory::class, $services);
        self::getContainer()->get(ImportPLCategoryTreeAction::class)(new ImportPLCategoryTreeCommand([
            new PLCategoryTreeNode(
                'services', null, $services->getName(), $services->getCode(), $services->getType(), $services->getFormat(), $flow,
                $services->getExpenseType(), $services->getWeightInParent(), $services->isVisible(), null, null, $services->getSortOrder(),
            ),
        ], (string) $this->company->getId(), false));
    }

    private function submitFlow(PLFlow $flow): void
    {
        $url = '/api/finance/pl-categories/'.$this->services->getId();
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $card = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $body = ['id' => null, 'parent' => $card['parentId'], 'flow' => $flow->value]
            + array_intersect_key($card, array_flip(['name', 'code', 'sortOrder', 'type', 'expenseType', 'format', 'weightInParent', 'formula', 'calcOrder']));
        $this->client->jsonRequest('PUT', $url, $body, ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'finance_documents_api')]);
    }

    private function assertRefused(string $message): void
    {
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($message, (string) json_decode((string) $this->client->getResponse()->getContent(), true)['error']['message']);
    }

    private function lock(string $day): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE companies SET finance_lock_before = ? WHERE id = ?', [$day, $this->company->getId()]);
    }

    private function storedFlow(): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT flow FROM pl_categories WHERE id = ?', [$this->services->getId()]);
    }

    /** @return list<string> */
    private function register(): array
    {
        /** @var list<string> $rows */
        $rows = $this->em()->getConnection()->fetchFirstColumn(
            "SELECT t.date || ' ' || COALESCE(c.name, '—') || ' ' || t.amount_income || ' ' || t.amount_expense
             FROM pl_daily_totals t LEFT JOIN pl_categories c ON c.id = t.pl_category_id
             WHERE t.company_id = ? ORDER BY t.date, c.name",
            [$this->company->getId()],
        );

        return $rows;
    }

    private function article(string $name, string $code): PLCategory
    {
        return PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid4()->toString())->forCompany($this->company)->withName($name)->withFlow(PLFlow::EXPENSE)->build()->setCode($code);
    }

    /** @param list<array{PLCategory, string}> $operations */
    private function document(string $day, array $operations, DocumentStatus $status = DocumentStatus::ACTIVE): void
    {
        $document = new Document(Uuid::uuid4()->toString(), $this->company);
        $document->setDate(new \DateTimeImmutable($day));
        $document->setStatus($status);
        $document->setProjectDirection($this->project);
        foreach ($operations as [$category, $amount]) {
            $operation = new DocumentOperation();
            $operation->setAmount($amount);
            $operation->setCategory($category);
            $document->addOperation($operation);
        }
        $this->em()->persist($document);
    }
}
