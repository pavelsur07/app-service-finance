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

        $checked = 0;
        foreach ([$periods, $projects] as $report) {
            foreach ($report['rows'] as $row) {
                foreach ($report['columns'] as $column) {
                    if (!$row['drill'] || null === $column['journal']) {
                        continue;
                    }
                    $client->request('GET', '/documents/operations', $column['journal'] + ['category' => $row['id'], 'includeChildren' => '1']);
                    self::assertResponseIsSuccessful();
                    self::assertSame($this->number($row['values'][$column['id']]), $this->journalResult($client), $row['name'].' / '.$column['label']);
                    ++$checked;
                }
            }
        }
        self::assertSame(20, $checked);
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
        self::assertSame($first->getId(), $byProjects[$first->getId()]['projectDirection'] ?? null);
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
    private function document(Company $company, ProjectDirection $project, string $date, array $operations): Document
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

    /** «Результат 1 234,50 ₽» из полосы итогов журнала. */
    private function journalResult(KernelBrowser $client): string
    {
        $text = $client->getCrawler()->filter('.vf-docs__total--result strong')->text();

        return $this->number(str_replace(["\u{2212}", '₽', ','], ['-', '', '.'], $text));
    }

    private function number(string $value): string
    {
        return bcadd((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value), '0', 2);
    }
}
