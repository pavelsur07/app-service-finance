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
        $preview = $this->preview('Расход', ['sortOrder' => '902']);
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
        $result = $this->preview('Расход', ['parent' => $next->getId()]);
        self::assertResponseIsSuccessful();
        $diff = array_column($result['rows'], 'delta', 'name');
        self::assertSame('140.00', $diff['Группа']);
        self::assertSame('-140.00', $diff['Другая']);
        self::assertSame('0.00', $diff['Итог']);
        $this->preview('Расход', ['parent' => $this->services->getId()]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testRejectBrokenCode(): void
    {
        $this->preview('Расход', ['code' => 'RENT']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testNewIndicatorPreviewMatchesSavedIndicator(): void
    {
        $crawler = $this->client->request('GET', '/pl-categories/new');
        $form = $crawler->filter('#pl-category-edit-form')->form();
        $values = $form->getPhpValues();
        $prefix = array_key_first($values);
        $fields = $values[$prefix];
        $fields['name'] = 'Остаток';
        $fields['code'] = 'BALANCE_TEST';
        $fields['type'] = $crawler->filter('select[id$="_type"] option[data-kind="KPI"]')->attr('value');
        $fields['formula'] = 'SERVICES + RENT';
        $fields['weightInParent'] = '1';
        $fields['sortOrder'] = '10';
        $payload = $fields;
        unset($payload['_token']);
        $this->client->jsonRequest('POST', '/pl-categories/assistant/impact', ['fields' => $payload, 'from' => '2026-01', 'to' => '2026-03'], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'finance_documents_api')]);
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('-702.00', $preview['rows'][0]['after']);
        $this->client->request('POST', '/pl-categories/new', [$prefix => $fields]);
        self::assertResponseRedirects();
        $check = $this->preview('Расход');
        self::assertSame($preview['rows'][0]['after'], array_column($check['rows'], 'before', 'name')['Остаток']);
    }

    public function testPreviewReversesOnlyTheEditedArticleAndDoesNotSave(): void
    {
        $initial = $this->register();
        $preview = $this->preview('Доход');
        self::assertResponseIsSuccessful();
        $row = $preview['rows'][0];
        self::assertSame('-140.00', $row['before']);
        self::assertSame('140.00', $row['after']);
        self::assertSame('280.00', $row['delta']);
        self::assertSame($initial, $this->register());
        $this->submitFlow(PLFlow::INCOME);
        self::assertResponseRedirects();
        self::assertSame($row['after'], $this->preview('Доход')['rows'][0]['before']);
    }

    public function testPreviewRefusesWhenLocked(): void
    {
        $this->lock('2026-02-01');
        $this->preview('Доход');
        self::assertResponseStatusCodeSame(422);
    }

    /** @param array<string,mixed> $overrides
     * @return array<string,mixed> */
    private function preview(string $flow, array $overrides = []): array
    {
        $crawler = $this->client->request('GET', '/pl-categories/'.$this->services->getId().'/edit');
        $fields = $crawler->filter('#pl-category-edit-form')->form()->getPhpValues();
        $fields = reset($fields);
        $fields['flow'] = $crawler->filter('select[id$="_flow"] option')->reduce(static fn ($node): bool => $node->text() === $flow)->attr('value');
        unset($fields['_token']);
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

        self::assertResponseRedirects('/pl-categories/');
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
        self::assertResponseRedirects('/pl-categories/');
        self::assertContains('2026-03-20 Услуги 0.00 1.00', $this->register());
    }

    public function testDocumentsInClosedPeriodRefuseTheChange(): void
    {
        $this->lock('2026-02-01');
        $before = $this->register();

        $this->submitFlow(PLFlow::INCOME);

        self::assertResponseRedirects('/pl-categories/'.$this->services->getId().'/edit');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.text-bg-danger .toast-body', 'Нельзя сменить движение статьи «Услуги»: по ней есть документы в закрытом периоде (раньше 01.02.2026)');
        self::assertSame(PLFlow::EXPENSE->value, $this->storedFlow());
        self::assertSame($before, $this->register());
    }

    public function testClosedPeriodWithoutDocumentsOfTheCategoryDoesNotInterfere(): void
    {
        // Первый день открытого периода — сам день блокировки.
        $this->lock('2026-01-15');

        $this->submitFlow(PLFlow::INCOME);

        self::assertResponseRedirects('/pl-categories/');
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

        self::assertResponseRedirects('/pl-categories/'.$this->services->getId().'/edit');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.text-bg-danger .toast-body', 'Нет курса ЦБ РФ для USD');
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
        $crawler = $this->client->request('GET', '/pl-categories/'.$this->services->getId().'/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#pl-category-edit-form')->form();
        $select = $crawler->filter('select[id$="_flow"]');
        $option = $select->filter('option')->reduce(static fn ($node): bool => $node->text() === match ($flow) {
            PLFlow::INCOME => 'Доход',
            PLFlow::EXPENSE => 'Расход',
            PLFlow::NONE => 'Нейтральная / составная',
        });
        $form->setValues([(string) $select->attr('name') => (string) $option->attr('value')]);
        $this->client->submit($form);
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
