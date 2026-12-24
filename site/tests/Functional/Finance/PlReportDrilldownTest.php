<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\ProjectDirection;
use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Переход из ячейки отчёта ОПиУ в журнал операций: ссылка есть только там, где «Результат» журнала
 * по её фильтрам равен сумме ячейки.
 */
final class PlReportDrilldownTest extends WebTestCaseBase
{
    public function testEveryLinkedCellEqualsTheResultOfItsJournal(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $project = $this->project($company, 'Проект');
        $group = $this->category($company, 'Группа', null, PLCategoryType::SUBTOTAL);
        $sales = $this->category($company, 'Продажи', 'SALES', PLCategoryType::LEAF_INPUT, PLFlow::INCOME, $group);
        $rent = $this->category($company, 'Аренда', 'RENT', PLCategoryType::LEAF_INPUT, PLFlow::EXPENSE, $group);
        $weighted = $this->category($company, 'Со знаком', null, PLCategoryType::SUBTOTAL);
        $refunds = $this->category($company, 'Возвраты', 'REFUNDS', PLCategoryType::LEAF_INPUT, PLFlow::INCOME, $weighted)->setWeightInParent('-1');
        $margin = $this->category($company, 'Маржа', 'MARGIN', PLCategoryType::KPI)->setFormula('SALES + RENT');
        $formulaGroup = $this->category($company, 'Итог по формуле', 'FORMULA_TOTAL', PLCategoryType::SUBTOTAL)->setFormula('SALES');
        $this->category($company, 'Лист формулы', 'FORMULA_LEAF', PLCategoryType::LEAF_INPUT, PLFlow::INCOME, $formulaGroup);
        $this->em()->flush();

        $this->document($company, $project, '2026-08-10', [[$sales, '1000.00'], [$rent, '300.00'], [$refunds, '50.00']]);
        $this->document($company, $project, '2026-08-31', [[$sales, '0.40']]);
        $this->document($company, $project, '2026-09-01', [[$sales, '200.00']]);
        // Черновик и удалённый в отчёт не входят — журнал по ссылке их тоже не показывает.
        $this->document($company, $project, '2026-08-11', [[$sales, '500.00']])->setStatus(DocumentStatus::DRAFT);
        $this->document($company, $project, '2026-08-12', [[$rent, '70.00']])->markDeleted(null);
        $this->em()->flush();
        self::getContainer()->get(PLRegisterUpdater::class)->recalcRange($company, new \DateTimeImmutable('2026-08-01'), new \DateTimeImmutable('2026-09-30'));

        $periods = $this->api($client, 'grouping=month&from=2026-08-01&to=2026-09-30');
        self::assertNull($periods['journal_hint']);
        self::assertSame(
            ['dateFrom' => '2026-08-01', 'dateTo' => '2026-08-31', 'status' => 'ACTIVE'],
            $periods['columns'][0]['journal'],
        );
        $drill = array_column($periods['rows'], 'drill', 'id');
        self::assertTrue($drill[$group->getId()]);
        self::assertTrue($drill[$sales->getId()]);
        self::assertTrue($drill[$rent->getId()]);
        self::assertTrue($drill[$refunds->getId()]);
        self::assertFalse($drill[$weighted->getId()], 'вес −1: журнал сложил бы статью с плюсом');
        self::assertFalse($drill[$margin->getId()], 'KPI — формула, своих операций нет');
        self::assertFalse($drill[$formulaGroup->getId()], 'группа с формулой считается не суммой вложенных');

        $projects = $this->api($client, 'layout=projects&from=2026-08-01&to=2026-09-30');
        self::assertSame(
            ['dateFrom' => '2026-08-01', 'dateTo' => '2026-09-30', 'status' => 'ACTIVE', 'projectDirection' => $project->getId()],
            $projects['columns'][0]['journal'],
        );

        self::assertSame(20, $this->checkLinkedCells($client, [$periods, $projects]));
    }

    public function testOperationsOutsideTheReportTakeTheLinkOnlyFromTheirCells(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $project = $this->project($company, 'Проект');
        $group = $this->category($company, 'Группа', 'GROUP', PLCategoryType::SUBTOTAL, PLFlow::EXPENSE);
        $sales = $this->category($company, 'Продажи', 'SALES', PLCategoryType::LEAF_INPUT, PLFlow::INCOME, $group);
        $rent = $this->category($company, 'Аренда', 'RENT', PLCategoryType::LEAF_INPUT, PLFlow::EXPENSE, $group);
        $other = $this->category($company, 'Прочее', 'OTHER', PLCategoryType::LEAF_INPUT, PLFlow::INCOME);
        $this->em()->flush();

        $this->document($company, $project, '2026-08-10', [[$sales, '100.00'], [$rent, '30.00'], [$other, '10.00']]);
        // Регистр пропускает операцию без проекта, а группа не складывает операции на самой себе.
        $this->document($company, null, '2026-08-11', [[$sales, '40.00']]);
        $this->document($company, $project, '2026-09-05', [[$group, '25.00'], [$sales, '5.00']]);
        self::getContainer()->get(PLRegisterUpdater::class)->recalcRange($company, new \DateTimeImmutable('2026-08-01'), new \DateTimeImmutable('2026-09-30'));

        $periods = $this->api($client, 'grouping=month&from=2026-08-01&to=2026-09-30');
        $skip = array_column($periods['columns'], 'journal_skip', 'id');
        self::assertEqualsCanonicalizing([$sales->getId(), $group->getId()], $skip['20260801_20260831']);
        self::assertSame([$group->getId()], $skip['20260901_20260930']);
        self::assertStringContainsString('операции без проекта или на статье-группе', (string) $periods['journal_hint']);
        // Без пропуска журнал показал бы 140 при ячейке 100.
        $client->request('GET', '/documents/operations', $periods['columns'][0]['journal'] + ['category' => $sales->getId(), 'includeChildren' => '1']);
        self::assertSame('140.00', $this->journalResult($client));
        self::assertSame('100.00', $this->number($this->row($periods, (string) $sales->getId())['values']['20260801_20260831']));

        // Колонка проекта: операция без проекта в её журнал не попадёт, на группе — попадёт.
        $projects = $this->api($client, 'layout=projects&from=2026-09-30&to=2026-08-01');
        $skip = array_column($projects['columns'], 'journal_skip', 'id');
        self::assertSame([$group->getId()], $skip[$project->getId()]);
        self::assertEqualsCanonicalizing([$sales->getId(), $group->getId()], $skip['_total']);
        self::assertSame('2026-08-01', $projects['columns'][0]['journal']['dateFrom'], 'даты из адреса переставлены, как в отчёте');

        self::assertSame(10, $this->checkLinkedCells($client, [$periods, $projects]));
    }

    public function testSelectionTheJournalCannotFilterGivesAHintInsteadOfLinks(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $first = $this->project($company, 'Первый');
        $second = $this->project($company, 'Второй');
        $parent = $this->project($company, 'Родитель');
        $this->project($company, 'Вложенный')->setParent($parent);
        $centerA = new FinancialResponsibilityCenter((string) $company->getId(), 'CENTER_A', 'ЦФО А');
        $centerB = new FinancialResponsibilityCenter((string) $company->getId(), 'CENTER_B', 'ЦФО Б');
        // Третий ЦФО: два из двух — это «все», без ограничения.
        foreach ([$centerA, $centerB, new FinancialResponsibilityCenter((string) $company->getId(), 'CENTER_C', 'ЦФО В')] as $center) {
            $this->em()->persist($center);
        }
        $this->em()->flush();
        $range = 'from=2026-08-01&to=2026-08-31';
        $journals = static fn (array $report): array => array_column($report['columns'], 'journal', 'id');

        $twoProjects = $this->api($client, $range.'&'.http_build_query(['projectFiltersPresent' => 1, 'projectDirectionIds' => [$first->getId(), $second->getId()]]));
        self::assertStringContainsString('несколько проектов', (string) $twoProjects['journal_hint']);
        self::assertSame([null], array_values($journals($twoProjects)));

        $nested = $this->api($client, $range.'&projectDirectionId='.$parent->getId());
        self::assertStringContainsString('«Родитель» есть вложенные', (string) $nested['journal_hint']);
        self::assertSame([null], array_values($journals($nested)));

        $twoCenters = $this->api($client, $range.'&'.http_build_query(['responsibilityCenterFiltersPresent' => 1, 'responsibilityCenterIds' => [$centerA->getId(), $centerB->getId()]]));
        self::assertStringContainsString('несколько ЦФО', (string) $twoCenters['journal_hint']);

        $one = $this->api($client, $range.'&'.http_build_query([
            'projectFiltersPresent' => 1, 'projectDirectionIds' => [$first->getId()],
            'responsibilityCenterFiltersPresent' => 1, 'responsibilityCenterIds' => [$centerA->getId()],
        ]));
        self::assertNull($one['journal_hint']);
        self::assertSame(
            ['dateFrom' => '2026-08-01', 'dateTo' => '2026-08-31', 'status' => 'ACTIVE', 'projectDirection' => $first->getId(), 'responsibilityCenter' => $centerA->getId()],
            $one['columns'][0]['journal'],
        );

        // Ничего не выбрано — отчёт из нулей, объяснять нечего.
        $none = $this->api($client, $range.'&projectFiltersPresent=1');
        self::assertNull($none['journal_hint']);
        self::assertSame([null], array_values($journals($none)));

        // По проектам: колонка родителя и «Итого» (сумма колонок считает вложенный дважды) — без перехода.
        $byProjects = $journals($this->api($client, 'layout=projects&'.$range));
        self::assertNull($byProjects[$parent->getId()]);
        self::assertNull($byProjects['_total']);
        self::assertStringContainsString('Колонки проектов с вложенными проектами и «Итого» без перехода', (string) $this->api($client, 'layout=projects&'.$range)['journal_hint']);
        $twoInProjects = $this->api($client, 'layout=projects&'.$range.'&'.http_build_query(['projectFiltersPresent' => 1, 'projectDirectionIds' => [$first->getId(), $second->getId()]]));
        self::assertSame('Из «Итого» перейти к операциям нельзя: журнал фильтрует по одному проекту без вложенных.', $twoInProjects['journal_hint']);
        self::assertSame($first->getId(), $journals($twoInProjects)[$first->getId()]['projectDirection'] ?? null);
        self::assertSame($first->getId(), $byProjects[$first->getId()]['projectDirection'] ?? null);
    }

    public function testAllProjectsMarkerKeepsTheTotalAndIncludesLaterProjects(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $parent = $this->project($company, 'Родитель');
        $child = $this->project($company, 'Вложенный')->setParent($parent);
        $sales = $this->category($company, 'Продажи', 'SALES', PLCategoryType::LEAF_INPUT, PLFlow::INCOME);
        $this->document($company, $child, '2026-08-10', [[$sales, '100.00']]);
        $period = [new \DateTimeImmutable('2026-08-01'), new \DateTimeImmutable('2026-08-31')];
        self::getContainer()->get(PLRegisterUpdater::class)->recalcRange($company, ...$period);
        $this->em()->clear();

        $total = fn (array $report): string => $this->number($this->row($report, (string) $sales->getId())['values']['_total']);
        $range = 'layout=projects&from=2026-08-01&to=2026-08-31';
        $all = $this->api($client, $range.'&projectFiltersPresent=all');
        $listed = $this->api($client, $range.'&'.http_build_query(['projectFiltersPresent' => 1, 'projectDirectionIds' => [$parent->getId(), $child->getId()]]));
        self::assertSame($listed, $all, '«Все» — тот же отчёт, что и полный список');
        self::assertNull($all['filters']['project_ids']);
        self::assertSame('100.00', $total($all), 'вложенный проект посчитан один раз');
        self::assertSame('200.00', $total($this->api($client, $range)), 'без маркера «Итого» — по-прежнему сумма колонок');

        $company = $this->em()->find(Company::class, $company->getId());
        $category = $this->em()->find(PLCategory::class, $sales->getId());
        self::assertNotNull($company);
        self::assertNotNull($category);
        $later = $this->project($company, 'Новый');
        $this->document($company, $later, '2026-08-12', [[$category, '7.00']]);
        self::getContainer()->get(PLRegisterUpdater::class)->recalcRange($company, ...$period);
        $after = $this->api($client, $range.'&projectFiltersPresent=all');
        self::assertContains($later->getId(), array_column($after['columns'], 'id'));
        self::assertSame('107.00', $total($after));
    }

    /**
     * Каждая ячейка со ссылкой: «Результат» журнала по её фильтрам равен сумме ячейки.
     *
     * @param list<array<string, mixed>> $reports
     */
    private function checkLinkedCells(KernelBrowser $client, array $reports): int
    {
        $checked = 0;
        foreach ($reports as $report) {
            foreach ($report['rows'] as $row) {
                foreach ($report['columns'] as $column) {
                    if (!$row['drill'] || null === $column['journal'] || \in_array($row['id'], $column['journal_skip'], true)) {
                        continue;
                    }
                    $client->request('GET', '/documents/operations', $column['journal'] + ['category' => $row['id'], 'includeChildren' => '1']);
                    self::assertResponseIsSuccessful();
                    self::assertSame($this->number($row['values'][$column['id']]), $this->journalResult($client), $row['name'].' / '.$column['label']);
                    ++$checked;
                }
            }
        }

        return $checked;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, mixed>
     */
    private function row(array $report, string $id): array
    {
        foreach ($report['rows'] as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        self::fail('нет строки '.$id);
    }

    private function login(KernelBrowser $client): Company
    {
        $user = UserBuilder::aUser()->withEmail(sprintf('pl-drilldown-%d@example.test', random_int(1000, 999999)))->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return $company;
    }

    private function project(Company $company, string $name): ProjectDirection
    {
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, $name);
        $this->em()->persist($project);

        return $project;
    }

    private function category(Company $company, string $name, ?string $code, PLCategoryType $type, PLFlow $flow = PLFlow::NONE, ?PLCategory $parent = null): PLCategory
    {
        $category = (new PLCategory(Uuid::uuid4()->toString(), $company))
            ->setName($name)
            ->setCode($code)
            ->setType($type)
            ->setFlow($flow)
            ->setParent($parent);
        $this->em()->persist($category);

        return $category;
    }

    /** @param list<array{PLCategory, string}> $operations */
    private function document(Company $company, ?ProjectDirection $project, string $date, array $operations): Document
    {
        $document = new Document(Uuid::uuid4()->toString(), $company);
        $document->setDate(new \DateTimeImmutable($date));
        $document->setProjectDirection($project);
        foreach ($operations as [$category, $amount]) {
            $operation = new DocumentOperation();
            $operation->setCategory($category);
            $operation->setAmount($amount);
            $document->addOperation($operation);
            $this->em()->persist($operation);
        }
        $this->em()->persist($document);
        $this->em()->flush();

        return $document;
    }

    /** @return array<string, mixed> */
    private function api(KernelBrowser $client, string $query): array
    {
        $client->request('GET', '/api/finance/pl-report?'.$query);
        self::assertResponseIsSuccessful($query);
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    /** Результат JSON-журнала, который загружает остров после перехода по ссылке. */
    private function journalResult(KernelBrowser $client): string
    {
        self::assertResponseIsSuccessful();
        self::assertCount(1, $client->getCrawler()->filter('[data-island="finance-documents"]'));
        $query = $client->getRequest()->query->all();
        $client->request('GET', '/api/finance/documents/operations', $query);
        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsString($payload['totals']['result']);

        return $this->number($payload['totals']['result']);
    }

    private function number(string $value): string
    {
        return bcadd((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value), '0', 2);
    }
}
