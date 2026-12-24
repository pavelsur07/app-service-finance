<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\ProjectDirection;
use App\Finance\Entity\PLCategory;
use App\Finance\Entity\PLDailyTotal;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLFlow;
use App\Finance\Enum\PLValueFormat;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class PlReportPreviewControllerTest extends WebTestCaseBase
{
    public function testPreviewOpensAndSeedsPlStructure(): void
    {
        $client = static::createClient();
        $company = $this->loginWithCompany($client, 'pl-report-preview@example.test');

        $client->request('GET', '/finance/report/preview');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.report-screen main[data-report-scroll] > [data-island="pl-report"]');
        self::assertGreaterThan(
            0,
            $this->em()->getRepository(PLCategory::class)->count(['company' => $company]),
        );
    }

    public function testApiReturnsTheSameValuesAsJsonExport(): void
    {
        $client = static::createClient();
        $company = $this->loginWithCompany($client, 'pl-report-preview-accounting-format@example.test');
        $project = new ProjectDirection(
            '33333333-3333-3333-3333-000000000961',
            $company,
            'Project',
        );
        $negativeCategory = (new PLCategory('33333333-3333-3333-3333-000000000962', $company))
            ->setName('Negative row')
            ->setCode('NEGATIVE_ROW')
            ->setFlow(PLFlow::EXPENSE);
        $positiveCategory = (new PLCategory('33333333-3333-3333-3333-000000000963', $company))
            ->setName('Positive row')
            ->setCode('POSITIVE_ROW')
            ->setFlow(PLFlow::INCOME);
        $zeroCategory = (new PLCategory('33333333-3333-3333-3333-000000000964', $company))
            ->setName('Zero row')
            ->setCode('ZERO_ROW')
            ->setFlow(PLFlow::INCOME);
        $negativeTotal = (new PLDailyTotal(
            '33333333-3333-3333-3333-000000000965',
            $company,
            $project,
            new \DateTimeImmutable('2026-08-10'),
            $negativeCategory,
        ))->setAmountExpense('1234.50');
        $positiveTotal = (new PLDailyTotal(
            '33333333-3333-3333-3333-000000000966',
            $company,
            $project,
            new \DateTimeImmutable('2026-08-10'),
            $positiveCategory,
        ))->setAmountIncome('1234.50');

        foreach ([$project, $negativeCategory, $positiveCategory, $zeroCategory, $negativeTotal, $positiveTotal] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $query = 'grouping=month&from=2026-08-01&to=2026-08-31';
        $expected = [(string) $negativeCategory->getId() => '-1 234.50', (string) $positiveCategory->getId() => '1 234.50', (string) $zeroCategory->getId() => '0.00'];
        $periods = $this->api($client, $query);
        self::assertSame([[
            'id' => '20260801_20260831',
            'label' => '2026-08',
            'is_shared' => false,
            'journal' => ['dateFrom' => '2026-08-01', 'dateTo' => '2026-08-31', 'status' => 'ACTIVE'],
            'journal_skip' => [],
        ]], $periods['columns']);
        $projects = $this->api($client, 'layout=projects&'.$query);
        self::assertSame(['Project', 'Итого'], array_column($projects['columns'], 'label'));
        foreach ($expected as $rowId => $value) {
            self::assertSame(['20260801_20260831' => $value], $this->row($periods, $rowId)['values']);
            self::assertSame([(string) $project->getId() => $value, '_total' => $value], $this->row($projects, $rowId)['values']);
            self::assertSame('MONEY', $this->row($periods, $rowId)['format']);
        }

        $client->request('GET', '/finance/report/preview/json?'.$query);
        self::assertResponseIsSuccessful();
        $payload = $this->responsePayload($client);
        $negativeRow = array_values(array_filter(
            $payload['rows'],
            static fn (array $row): bool => $negativeCategory->getId() === $row['id'],
        ));
        self::assertCount(1, $negativeRow);
        self::assertSame('-1 234.50', array_values($negativeRow[0]['values'])[0]);
    }

    public function testApiReturnsTreeDepthInTraversalOrder(): void
    {
        $client = static::createClient();
        $company = $this->loginWithCompany($client, 'pl-report-preview-row-weight@example.test');
        $parent = (new PLCategory('33333333-3333-3333-3333-000000000951', $company))
            ->setName('Parent row')
            ->setCode('PARENT_ROW')
            ->setType(PLCategoryType::SUBTOTAL)
            ->setFlow(PLFlow::EXPENSE);
        $middle = (new PLCategory('33333333-3333-3333-3333-000000000952', $company))
            ->setName('Middle row')
            ->setCode('MIDDLE_ROW')
            ->setType(PLCategoryType::SUBTOTAL)
            ->setParent($parent)
            ->setFlow(PLFlow::EXPENSE);
        $leaf = (new PLCategory('33333333-3333-3333-3333-000000000953', $company))
            ->setName('Leaf row')
            ->setCode('LEAF_ROW')
            ->setParent($middle)
            ->setFlow(PLFlow::EXPENSE);
        $project = new ProjectDirection(
            '33333333-3333-3333-3333-000000000954',
            $company,
            'Project',
        );

        foreach ([$parent, $middle, $leaf, $project] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        foreach (['', 'layout=projects'] as $query) {
            $rows = $this->api($client, $query)['rows'];
            self::assertSame(
                [[$parent->getId(), 1], [$middle->getId(), 2], [$leaf->getId(), 3]],
                array_map(static fn (array $row): array => [$row['id'], $row['level']], $rows),
                $query,
            );
        }
    }

    public function testPagePropsAndApiShareResolvedFilters(): void
    {
        $client = static::createClient();
        $company = $this->loginWithCompany($client, 'pl-report-preview-filter-card@example.test');
        $projectA = new ProjectDirection('33333333-3333-3333-3333-000000000931', $company, 'Project A');
        $projectB = new ProjectDirection('33333333-3333-3333-3333-000000000932', $company, 'Project B');
        $centerA = new FinancialResponsibilityCenter((string) $company->getId(), 'CENTER_A', 'Center A');
        $centerB = new FinancialResponsibilityCenter((string) $company->getId(), 'CENTER_B', 'Center B');

        foreach ([$projectA, $projectB, $centerA, $centerB] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $query = [
            'from' => '2026-02-10',
            'to' => '2026-07-15',
            'grouping' => 'quarter',
            'layout' => 'periods',
            'show_meta' => '1',
            'projectFiltersPresent' => '1',
            'responsibilityCenterFiltersPresent' => '1',
            'projectDirectionIds' => [$projectA->getId()],
            'responsibilityCenterIds' => [$centerA->getId()],
        ];
        $filters = [
            'from' => '2026-02-10',
            'to' => '2026-07-15',
            'grouping' => 'quarter',
            'layout' => 'periods',
            'show_meta' => true,
            'project_ids' => [$projectA->getId()],
            'center_ids' => [$centerA->getId()],
        ];
        $props = $this->pageProps($client, $query);

        self::assertSame('Отчёт о прибылях и убытках', $client->getCrawler()->filter('title')->text());
        self::assertSame($company->getId(), $props['companyId']);
        self::assertSame($filters, $props['filters']);
        self::assertSame($filters, $this->api($client, http_build_query($query))['filters']);
        self::assertIsArray($props['projects']);
        self::assertContains(['id' => $projectB->getId(), 'name' => 'Project B'], $props['projects']);
        self::assertContains(['id' => $centerB->getId(), 'name' => 'Center B'], $props['centers']);
        self::assertSame(
            ['api' => '/api/finance/pl-report', 'xlsx' => '/finance/report/preview/xlsx', 'json' => '/finance/report/preview/json', 'journal' => '/documents/operations'],
            $props['routes'],
        );

        $month = new \DateTimeImmutable('first day of this month');
        self::assertSame(['С начала года', 'Последние 3 месяца', 'Предыдущий месяц', 'Текущий месяц'], array_column($props['presets'], 'label'));
        self::assertSame(
            ['label' => 'Предыдущий месяц', 'from' => $month->modify('-1 month')->format('Y-m-d'), 'to' => $month->modify('-1 day')->format('Y-m-d')],
            $props['presets'][2],
        );

        $none = $this->api($client, 'projectFiltersPresent=1&responsibilityCenterFiltersPresent=1')['filters'];
        self::assertSame([], $none['project_ids']);
        self::assertSame([], $none['center_ids']);

        // Прежние ссылки: одиночный проект сужает «По периодам», а колонки «По проектам» — никогда.
        $single = 'projectDirectionId='.$projectA->getId();
        self::assertSame([$projectA->getId()], $this->api($client, $single)['filters']['project_ids']);
        $legacyProjects = $this->api($client, 'layout=projects&'.$single);
        self::assertNull($legacyProjects['filters']['project_ids']);
        self::assertCount(\count($props['projects']) + 1, $legacyProjects['columns']);
    }

    public function testApiRejectsAnotherActiveCompany(): void
    {
        $client = static::createClient();
        $company = $this->loginWithCompany($client, 'pl-report-preview-company-changed@example.test');

        $report = $this->api($client, 'company='.$company->getId());
        self::assertSame([], $report['rows']);
        self::assertSame([], $report['projects']);

        $client->request('GET', '/api/finance/pl-report?company=33333333-3333-3333-3333-000000000999');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('company_changed', $this->responsePayload($client)['error']['code']);
    }

    public function testXlsxExportUsesCurrentLayoutFiltersAndNumericValues(): void
    {
        $client = static::createClient();
        $company = $this->loginWithCompany($client, 'pl-report-preview-xlsx@example.test');
        $projectA = new ProjectDirection('33333333-3333-3333-3333-000000000971', $company, 'Alpha project');
        $projectB = new ProjectDirection('33333333-3333-3333-3333-000000000972', $company, 'Beta project');
        $category = (new PLCategory('33333333-3333-3333-3333-000000000973', $company))
            ->setName('XLSX revenue')
            ->setCode('XLSX_REVENUE')
            ->setFormat(PLValueFormat::PERCENT)
            ->setFlow(PLFlow::INCOME);
        $totalA = (new PLDailyTotal(
            '33333333-3333-3333-3333-000000000974',
            $company,
            $projectA,
            new \DateTimeImmutable('2026-08-10'),
            $category,
        ))->setAmountIncome('0.25');
        $totalB = (new PLDailyTotal(
            '33333333-3333-3333-3333-000000000975',
            $company,
            $projectB,
            new \DateTimeImmutable('2026-08-10'),
            $category,
        ))->setAmountIncome('0.50');

        $foreignUser = UserBuilder::aUser()->withIndex(2)->withEmail('pl-report-preview-xlsx-foreign@example.test')->build();
        $foreignCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($foreignUser)->build();
        $foreignProject = new ProjectDirection(
            '33333333-3333-3333-3333-000000000976',
            $foreignCompany,
            'Foreign project',
        );

        foreach ([$projectA, $projectB, $category, $totalA, $totalB, $foreignUser, $foreignCompany, $foreignProject] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $client->request('GET', '/finance/report/preview/xlsx', [
            'from' => '2026-08-01',
            'to' => '2026-08-31',
            'grouping' => 'month',
            'layout' => 'periods',
            'show_meta' => '1',
            'projectFiltersPresent' => '1',
            'projectDirectionIds' => [$projectA->getId(), $foreignProject->getId()],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $client->getResponse()->headers->get('Content-Type'),
        );
        self::assertStringContainsString(
            'pl-report_periods_2026-08-01_2026-08-31.xlsx',
            (string) $client->getResponse()->headers->get('Content-Disposition'),
        );
        $periodContent = (string) $client->getInternalResponse()->getContent();
        $periodRows = $this->readXlsxRows($periodContent);
        self::assertSame(['Строка', 'Код', 'Тип', '2026-08'], $periodRows[0]);
        $periodRow = $this->xlsxRowByValue($periodRows, 1, 'XLSX_REVENUE');
        self::assertSame('XLSX revenue', $periodRow[0]);
        self::assertSame(0.25, $periodRow[3]);
        self::assertSame('0.0%;(0.0%);0.0%', $this->xlsxNumberFormat($periodContent, 'D2'));

        $client->request('GET', '/finance/report/preview/xlsx', [
            'from' => '2026-08-01',
            'to' => '2026-08-31',
            'layout' => 'projects',
            'show_meta' => '1',
            'projectFiltersPresent' => '1',
            'projectDirectionIds' => [$projectA->getId(), $projectB->getId(), $foreignProject->getId()],
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'pl-report_projects_2026-08-01_2026-08-31.xlsx',
            (string) $client->getResponse()->headers->get('Content-Disposition'),
        );
        $projectContent = (string) $client->getInternalResponse()->getContent();
        $projectRows = $this->readXlsxRows($projectContent);
        self::assertSame(
            ['Строка', 'Код', 'Тип', 'Alpha project', 'Beta project', 'Итого'],
            $projectRows[0],
        );
        self::assertNotContains('Foreign project', $projectRows[0]);
        $projectRow = $this->xlsxRowByValue($projectRows, 1, 'XLSX_REVENUE');
        self::assertSame('XLSX revenue', $projectRow[0]);
        self::assertSame(0.25, $projectRow[3]);
        self::assertSame(0.5, $projectRow[4]);
        self::assertSame(0.75, $projectRow[5]);
        self::assertSame('0.0%;(0.0%);0.0%', $this->xlsxNumberFormat($projectContent, 'D2'));
    }

    public function testProjectsLayoutUsesDirectoryOrderForSelectedProjects(): void
    {
        $client = static::createClient();
        $company = $this->loginWithCompany($client, 'pl-report-preview-project-order@example.test');
        $parent = new ProjectDirection('33333333-3333-3333-3333-000000000941', $company, 'Parent project');
        // Names oppose sort values so sorting alphabetically would fail this regression test.
        $laterProject = (new ProjectDirection(
            '33333333-3333-3333-3333-000000000942',
            $company,
            'Alpha project',
        ))
            ->setParent($parent)
            ->setSort(20);
        $earlierProject = (new ProjectDirection(
            '33333333-3333-3333-3333-000000000943',
            $company,
            'Zulu project',
        ))
            ->setParent($parent)
            ->setSort(10);

        foreach ([$parent, $laterProject, $earlierProject] as $project) {
            $this->em()->persist($project);
        }
        $this->em()->flush();

        $query = [
            'layout' => 'projects',
            'projectFiltersPresent' => '1',
            'projectDirectionIds' => [$laterProject->getId(), $earlierProject->getId()],
        ];
        self::assertSame(
            ['Zulu project', 'Alpha project', 'Итого'],
            array_column($this->api($client, http_build_query($query))['columns'], 'label'),
        );

        $client->request('GET', '/finance/report/preview/json', $query);

        self::assertResponseIsSuccessful();
        $payload = $this->responsePayload($client);
        $expectedProjectIds = [$earlierProject->getId(), $laterProject->getId()];
        self::assertSame($expectedProjectIds, array_column($payload['projects'], 'id'));
        self::assertSame($expectedProjectIds, $payload['meta']['project_direction_ids']);
    }

    public function testLegacyDayAndWeekRangesStayExact(): void
    {
        $client = static::createClient();
        $this->loginWithCompany($client, 'pl-report-preview-legacy-range@example.test');

        foreach (['day', 'week'] as $grouping) {
            $filters = $this->api($client, 'from=2026-02-10&to=2026-03-15&grouping='.$grouping)['filters'];
            self::assertSame(['2026-02-10', '2026-03-15', $grouping], [$filters['from'], $filters['to'], $filters['grouping']]);
            self::assertNull($filters['project_ids']);
            self::assertNull($filters['center_ids']);
        }
    }

    public function testQuarterGroupingAndPluralFiltersAreValidatedForActiveCompany(): void
    {
        $client = static::createClient();
        $company = $this->loginWithCompany($client, 'pl-report-preview-multifilter@example.test');
        $projectA = new ProjectDirection('33333333-3333-3333-3333-000000000911', $company, 'Project A');
        $projectB = new ProjectDirection('33333333-3333-3333-3333-000000000912', $company, 'Project B');
        $centerA = new FinancialResponsibilityCenter((string) $company->getId(), 'CENTER_A', 'Center A');
        $centerB = new FinancialResponsibilityCenter((string) $company->getId(), 'CENTER_B', 'Center B');
        $category = (new PLCategory('33333333-3333-3333-3333-000000000914', $company))
            ->setName('Revenue test')
            ->setCode('REV_TEST')
            ->setFlow(PLFlow::INCOME);
        $allocatedTotal = new PLDailyTotal(
            '33333333-3333-3333-3333-000000000915',
            $company,
            $projectA,
            new \DateTimeImmutable('2026-08-01'),
            $category,
        );
        $allocatedTotal
            ->setAmountIncome('100.00')
            ->setAmountExpense('0.00')
            ->setResponsibilityCenterId($centerA->getId());
        $unallocatedTotal = new PLDailyTotal(
            '33333333-3333-3333-3333-000000000916',
            $company,
            $projectB,
            new \DateTimeImmutable('2026-08-01'),
            $category,
        );
        $unallocatedTotal
            ->setAmountIncome('25.00')
            ->setAmountExpense('0.00')
            ->setResponsibilityCenterId(null);

        $foreignUser = UserBuilder::aUser()->withIndex(2)->withEmail('pl-report-preview-foreign@example.test')->build();
        $foreignCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($foreignUser)->build();
        $foreignProject = new ProjectDirection('33333333-3333-3333-3333-000000000913', $foreignCompany, 'Foreign project');
        $foreignCenter = new FinancialResponsibilityCenter((string) $foreignCompany->getId(), 'FOREIGN', 'Foreign center');

        foreach ([$projectA, $projectB, $centerA, $centerB, $category, $allocatedTotal, $unallocatedTotal, $foreignUser, $foreignCompany, $foreignProject, $foreignCenter] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $client->request('GET', '/finance/report/preview');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/finance/report/preview/json', [
            'from' => '2026-02-01',
            'to' => '2026-07-15',
            'grouping' => 'quarter',
            'dimensionFiltersPresent' => '1',
            'projectDirectionIds' => [$projectA->getId(), $foreignProject->getId()],
            'responsibilityCenterIds' => [$centerA->getId(), $foreignCenter->getId()],
        ]);

        self::assertResponseIsSuccessful();
        $payload = $this->responsePayload($client);
        self::assertSame('quarter', $payload['meta']['grouping']);
        self::assertSame([$projectA->getId()], $payload['meta']['project_direction_ids']);
        self::assertSame([$centerA->getId()], $payload['meta']['responsibility_center_ids']);
        self::assertSame($projectA->getId(), $payload['meta']['project_direction_id']);
        self::assertSame($centerA->getId(), $payload['meta']['responsibility_center_id']);
        self::assertSame(
            [
                'I кв. 2026 (01.02.2026 — 31.03.2026)',
                'II кв. 2026',
                'III кв. 2026 (01.07.2026 — 15.07.2026)',
            ],
            array_column($payload['periods'], 'label'),
        );

        $client->request('GET', '/finance/report/preview/json', [
            'from' => '2026-02-01',
            'to' => '2026-07-15',
            'layout' => 'projects',
            'dimensionFiltersPresent' => '1',
            'projectDirectionIds' => [$projectA->getId()],
            'responsibilityCenterIds' => [$centerA->getId()],
        ]);

        self::assertResponseIsSuccessful();
        $projectsPayload = $this->responsePayload($client);
        self::assertSame([$projectA->getId()], array_column($projectsPayload['projects'], 'id'));

        $client->request('GET', '/finance/report/preview/json', [
            'projectDirectionId' => $projectA->getId(),
            'responsibilityCenterIds' => [$centerA->getId()],
        ]);

        self::assertResponseIsSuccessful();
        $mixedPayload = $this->responsePayload($client);
        self::assertSame([$projectA->getId()], $mixedPayload['meta']['project_direction_ids']);
        self::assertSame([$centerA->getId()], $mixedPayload['meta']['responsibility_center_ids']);

        $client->request('GET', '/finance/report/preview/json', [
            'projectFiltersPresent' => '1',
            'responsibilityCenterId' => $centerA->getId(),
        ]);

        self::assertResponseIsSuccessful();
        $perDimensionPayload = $this->responsePayload($client);
        self::assertSame([], $perDimensionPayload['meta']['project_direction_ids']);
        self::assertSame([$centerA->getId()], $perDimensionPayload['meta']['responsibility_center_ids']);

        $client->request('GET', '/finance/report/preview/json', [
            'dimensionFiltersPresent' => '1',
            'projectDirectionIds' => [],
            'responsibilityCenterIds' => [],
        ]);

        self::assertResponseIsSuccessful();
        $emptyPayload = $this->responsePayload($client);
        self::assertSame([], $emptyPayload['meta']['project_direction_ids']);
        self::assertSame([], $emptyPayload['meta']['responsibility_center_ids']);

        $client->request('GET', '/finance/report/preview/json', [
            'dimensionFiltersPresent' => '1',
            'projectDirectionIds' => [$projectA->getId(), $projectB->getId()],
            'responsibilityCenterIds' => [$centerA->getId(), $centerB->getId()],
        ]);

        self::assertResponseIsSuccessful();
        $allSelectedPayload = $this->responsePayload($client);
        self::assertNull($allSelectedPayload['meta']['project_direction_ids']);
        self::assertNull($allSelectedPayload['meta']['responsibility_center_ids']);

        $client->request('GET', '/finance/report/preview/json');
        self::assertResponseIsSuccessful();
        self::assertSame($this->responsePayload($client)['rows'], $allSelectedPayload['rows']);
    }

    public function testLegacySingularPreviewJsonMetadataRemainsCompatible(): void
    {
        $client = static::createClient();
        $this->loginWithCompany($client, 'pl-report-preview-legacy-filter@example.test');
        $invalidProjectId = '33333333-3333-3333-3333-000000000999';

        $client->request('GET', '/finance/report/preview/json', [
            'grouping' => 'day',
            'projectDirectionId' => $invalidProjectId,
            'responsibilityCenterId' => '33333333-3333-3333-3333-000000000998',
        ]);

        self::assertResponseIsSuccessful();
        $payload = $this->responsePayload($client);
        self::assertSame('day', $payload['meta']['grouping']);
        self::assertSame($invalidProjectId, $payload['meta']['project_direction_id']);
        self::assertNull($payload['meta']['responsibility_center_id']);
        self::assertNull($payload['meta']['project_direction_ids']);
        self::assertNull($payload['meta']['responsibility_center_ids']);
    }

    public function testExplicitEmptyPluralFiltersStayEmptyWithoutAvailableChoices(): void
    {
        $client = static::createClient();
        $this->loginWithCompany($client, 'pl-report-preview-empty-choices@example.test');

        $client->request('GET', '/finance/report/preview/json', [
            'dimensionFiltersPresent' => '1',
            'projectDirectionIds' => [],
            'responsibilityCenterIds' => [],
        ]);

        self::assertResponseIsSuccessful();
        $payload = $this->responsePayload($client);
        self::assertSame([], $payload['meta']['project_direction_ids']);
        self::assertSame([], $payload['meta']['responsibility_center_ids']);
    }

    public function testRecalcRedirectPreservesPluralFilterState(): void
    {
        $client = static::createClient();
        $this->loginWithCompany($client, 'pl-report-preview-recalc-redirect@example.test');
        $projectIds = ['33333333-3333-3333-3333-000000000921', '33333333-3333-3333-3333-000000000922'];
        $centerIds = ['33333333-3333-3333-3333-000000000923'];

        $client->request('POST', '/finance/report/preview/recalc', [
            '_token' => 'invalid',
            'from' => '2026-01-01',
            'to' => '2026-03-31',
            'grouping' => 'quarter',
            'layout' => 'projects',
            'show_meta' => '1',
            'dimensionFiltersPresent' => '1',
            'projectDirectionIds' => $projectIds,
            'responsibilityCenterIds' => $centerIds,
        ]);

        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertSame('quarter', $query['grouping']);
        self::assertSame('projects', $query['layout']);
        self::assertSame('1', $query['show_meta']);
        self::assertSame('1', $query['dimensionFiltersPresent']);
        self::assertSame($projectIds, $query['projectDirectionIds']);
        self::assertSame($centerIds, $query['responsibilityCenterIds']);

        $client->request('POST', '/finance/report/preview/recalc', [
            '_token' => 'invalid',
            'projectDirectionIds' => $projectIds,
            'responsibilityCenterId' => $centerIds[0],
        ]);

        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $mixedQuery);
        self::assertArrayNotHasKey('dimensionFiltersPresent', $mixedQuery);
        self::assertArrayNotHasKey('responsibilityCenterIds', $mixedQuery);
        self::assertSame($projectIds, $mixedQuery['projectDirectionIds']);
        self::assertSame($centerIds[0], $mixedQuery['responsibilityCenterId']);

        $client->request('POST', '/finance/report/preview/recalc', [
            '_token' => 'invalid',
            'projectFiltersPresent' => '1',
            'responsibilityCenterFiltersPresent' => '1',
        ]);

        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $perDimensionQuery);
        self::assertSame('1', $perDimensionQuery['projectFiltersPresent']);
        self::assertSame('1', $perDimensionQuery['responsibilityCenterFiltersPresent']);
        self::assertArrayNotHasKey('projectDirectionIds', $perDimensionQuery);
        self::assertArrayNotHasKey('responsibilityCenterIds', $perDimensionQuery);

        $client->request('POST', '/finance/report/preview/recalc', ['_token' => 'invalid', 'projectFiltersPresent' => 'all']);
        self::assertResponseRedirects();
        self::assertStringContainsString('projectFiltersPresent=all', (string) $client->getResponse()->headers->get('Location'));
    }

    /** @return array<string, mixed> */
    private function api(KernelBrowser $client, string $query = ''): array
    {
        $client->request('GET', '/api/finance/pl-report?'.$query);
        self::assertResponseIsSuccessful($query);

        return $this->responsePayload($client);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function pageProps(KernelBrowser $client, array $query): array
    {
        $crawler = $client->request('GET', '/finance/report/preview', $query);
        self::assertResponseIsSuccessful();
        $props = json_decode((string) $crawler->filter('[data-island="pl-report"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);

        return $props;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, mixed>
     */
    private function row(array $report, string $id): array
    {
        return array_column($report['rows'], null, 'id')[$id] ?? self::fail('Нет строки '.$id);
    }

    /** @return array<string, mixed> */
    private function responsePayload(KernelBrowser $client): array
    {
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    /**
     * @return list<list<mixed>>
     */
    private function readXlsxRows(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'pl_report_export_test_');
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

                break;
            }
        } finally {
            $reader->close();
            unlink($path);
        }

        return $rows;
    }

    /**
     * @param list<list<mixed>> $rows
     *
     * @return list<mixed>
     */
    private function xlsxRowByValue(array $rows, int $column, mixed $value): array
    {
        foreach ($rows as $row) {
            if (($row[$column] ?? null) === $value) {
                return $row;
            }
        }

        self::fail(sprintf('XLSX row with value "%s" in column %d not found.', (string) $value, $column));
    }

    private function xlsxNumberFormat(string $content, string $coordinate): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pl_report_format_test_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);

        try {
            $spreadsheet = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);

            return $spreadsheet->getActiveSheet()->getStyle($coordinate)->getNumberFormat()->getFormatCode();
        } finally {
            if (isset($spreadsheet)) {
                $spreadsheet->disconnectWorksheets();
            }
            unlink($path);
        }
    }

    /** Формат строки уходит острову вместе со значением: «%», «Коэф.» и «Кол-во» — не деньги. */
    public function testNonMoneyRowsKeepTheirFormat(): void
    {
        $client = static::createClient();
        $company = $this->loginWithCompany($client, 'pl-report-preview-non-money@example.test');
        $project = new ProjectDirection('33333333-3333-3333-3333-000000000981', $company, 'Project');
        $entities = [$project];
        $expected = [];
        foreach ([
            ['33333333-3333-3333-3333-000000000982', PLValueFormat::PERCENT, '0.25', '25.0 %'],
            ['33333333-3333-3333-3333-000000000983', PLValueFormat::RATIO, '1.50', '1.5000'],
            ['33333333-3333-3333-3333-000000000984', PLValueFormat::QTY, '3', '3.00'],
        ] as $i => [$id, $format, $amount, $text]) {
            $category = (new PLCategory($id, $company))
                ->setName('Row '.$format->value)
                ->setCode('ROW_'.$format->value)
                ->setFlow(PLFlow::INCOME)
                ->setFormat($format);
            $entities[] = $category;
            $entities[] = (new PLDailyTotal(
                sprintf('33333333-3333-3333-3333-00000000099%d', $i),
                $company,
                $project,
                new \DateTimeImmutable('2026-08-10'),
                $category,
            ))->setAmountIncome($amount);
            $expected[$id] = [$format->value, $text];
        }
        foreach ($entities as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        foreach (['', 'layout=projects&'] as $layout) {
            $report = $this->api($client, $layout.'grouping=month&from=2026-08-01&to=2026-08-31');
            foreach ($expected as $rowId => [$format, $text]) {
                $row = $this->row($report, $rowId);
                self::assertSame($format, $row['format'], $layout);
                self::assertSame($text, array_values($row['values'])[0], $layout);
            }
        }
    }

    private function loginWithCompany(KernelBrowser $client, string $email): Company
    {
        $user = UserBuilder::aUser()->withEmail($email)->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return $company;
    }
}
