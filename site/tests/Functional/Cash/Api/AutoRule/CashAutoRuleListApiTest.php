<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api\AutoRule;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\Profiler\Profile;

/** GET /api/cash/auto-rules: список автоправил для острова. */
final class CashAutoRuleListApiTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    private const URL = '/api/cash/auto-rules';
    private const ADS = '66666666-6666-6666-6666-666666666601';

    public function testRowCarriesReadyTextsAndMetricsOfEveryRevision(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $rule = $this->em()->find(CashTransactionAutoRule::class, self::ADS);
        self::assertInstanceOf(CashTransactionAutoRule::class, $rule);
        $rule->setOperationType(CashTransactionAutoRuleOperationType::OUTFLOW);
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DATE,
            operator: CashTransactionAutoRuleConditionOperator::BETWEEN,
            value: '2026-01-01',
            valueTo: '2026-01-31',
        ));
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::INN,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: '7700000000',
            group: CashTransactionAutoRuleConditionGroup::EXCLUSION,
        ));
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $tx = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($company)->withMoneyAccount($account)->build();
        $this->em()->persist($account);
        $this->em()->persist($tx);
        // Назначение прежней версией: в строке показатели всех версий, текущая — нулями.
        $this->em()->persist(new AuditLog((string) $company->getId(), CashTransaction::class, (string) $tx->getId(), AuditLogAction::UPDATE, [
            'autoRules' => ['cashflowCategory' => ['id' => self::ADS, 'revision' => 1]],
            'changes' => ['cashflowCategory' => ['before' => null, 'after' => 'маркетинг']],
        ], createdAt: new \DateTimeImmutable('2026-01-04')));
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement('UPDATE cash_transaction_auto_rule SET revision = 2 WHERE id = ?', [self::ADS]);
        $this->login($client, $user, $company);

        $body = $this->getJson($client, self::URL.'?from=2026-01-01&to=2026-01-31');

        self::assertSame(2, $body['total']);
        self::assertSame(50, $body['limit']);
        self::assertTrue($body['has_any_rule']);
        self::assertTrue($body['can_write']);
        self::assertSame('Учёт конфликтов начнётся при первой обработке операции.', $body['observation_note']);
        self::assertSame(['category' => null, 'include_children' => false, 'action' => null, 'operation_type' => null, 'status' => 'active', 'q' => '', 'from' => '2026-01-01', 'to' => '2026-01-31'], $body['filters']);
        self::assertSame(['assigned', 'corrected', 'conflicts'], array_column($body['metrics'], 'value'));
        self::assertSame(['Назначено', 'Исправлено', 'Конфликты'], array_column($body['metrics'], 'short_label'));
        self::assertSame(['active', 'disabled', 'all'], array_column($body['options']['status'], 'value'));
        // Порядок — по созданию, как на странице.
        self::assertSame([self::ADS, '66666666-6666-6666-6666-666666666602'], array_column($body['items'], 'id'));

        $row = $body['items'][0];
        self::assertSame('OUTFLOW', $row['operation_type']);
        self::assertSame('Отток', $row['operation_type_label']);
        self::assertSame(
            'Назначение содержит «Яндекс Директ» · Название контрагента содержит «яндекс» · Дата от 01.01.2026 до 31.01.2026 · Исключение. ИНН = «7700000000»',
            $row['conditions_text'],
        );
        self::assertSame('automatic', $row['mode']);
        self::assertSame('Применять автоматически', $row['mode_label']);
        self::assertFalse($row['legacy_update']);
        self::assertFalse($row['duplicate_conditions']);
        self::assertNull($row['category_issue']);
        self::assertSame(['id' => '44444444-4444-4444-4444-444444444404', 'name' => 'Маркетинг'], $row['category']);
        self::assertSame(['id' => '55555555-5555-5555-5555-555555555503', 'name' => 'ООО Ромашка'], $row['counterparty']);
        self::assertNull($row['project']);
        self::assertNull($row['responsibility_center']);
        self::assertSame(2, $row['revision']);
        self::assertSame([
            ['revision' => 2, 'assigned' => 0, 'corrected' => 0, 'conflicts' => 0, 'confirmed' => 0, 'unknown' => 0, 'matched' => 0],
            ['revision' => 1, 'assigned' => 1, 'corrected' => 0, 'conflicts' => 0, 'confirmed' => 0, 'unknown' => 0, 'matched' => 1],
        ], $row['revisions']);

        self::assertSame('Назначение содержит «за аренду помещения»', $body['items'][1]['conditions_text']);

        $this->em()->getConnection()->insert('cash_auto_rule_observation', ['company_id' => $company->getId(), 'started_at' => '2026-03-09 14:45:00']);
        self::assertSame('Конфликты учитываются с 09.03.2026.', $this->getJson($client, self::URL.'?from=2026-01-01&to=2026-01-31')['observation_note']);
    }

    public function testFiltersSearchAndStatusMatchThePage(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $marketing = $this->em()->find(CashflowCategory::class, '44444444-4444-4444-4444-444444444404');
        self::assertInstanceOf(CashflowCategory::class, $marketing);
        $group = CashflowCategoryBuilder::aCashflowCategory()->withId('44444444-4444-4444-4444-444444444405')->withCompany($company)->withName('Расходы')->build();
        $this->em()->persist($group);
        $marketing->setParent($group);
        $legacy = $this->em()->find(CashTransactionAutoRule::class, '66666666-6666-6666-6666-666666666602');
        self::assertInstanceOf(CashTransactionAutoRule::class, $legacy);
        $legacy->setAction(CashTransactionAutoRuleAction::UPDATE)->setOperationType(CashTransactionAutoRuleOperationType::INFLOW);
        $this->em()->flush();
        $this->login($client, $user, $company);
        $names = fn (string $query): array => array_column($this->getJson($client, self::URL.$query)['items'], 'name');

        self::assertSame(['Реклама Яндекса'], $names('?q=реклама'));
        self::assertSame(['Реклама Яндекса'], $names('?q=ромашка'));
        self::assertSame(['Аренда офиса'], $names('?q=за+аренду+помещения'));
        self::assertSame([], $names('?q=%25'));
        self::assertSame([], $names('?q=_'), '_ — не шаблон одного символа.');
        $upper = $this->getJson($client, self::URL.'?q=ЯНДЕКС');
        self::assertSame([['Реклама Яндекса'], 1], [array_column($upper['items'], 'name'), $upper['total']], 'Без учёта регистра; два подходящих условия — одна строка и один в счётчике.');
        self::assertSame(['Старое правило'], $names('?status=disabled'));
        self::assertSame(['Реклама Яндекса', 'Аренда офиса', 'Старое правило'], $names('?status=all'));
        self::assertSame(['Реклама Яндекса', 'Аренда офиса'], $names('?status=unknown'));
        self::assertSame([], $names('?category=44444444-4444-4444-4444-444444444405'));
        self::assertSame(['Реклама Яндекса', 'Аренда офиса'], $names('?category=44444444-4444-4444-4444-444444444405&includeChildren=1'));
        self::assertSame(['Аренда офиса'], $names('?action=UPDATE'));
        self::assertSame(['Аренда офиса'], $names('?operationType=INFLOW'));
        self::assertSame(['Реклама Яндекса', 'Аренда офиса'], $names('?operationType=SIDEWAYS'));
        $legacyRow = $this->getJson($client, self::URL.'?action=UPDATE')['items'][0];
        self::assertTrue($legacyRow['legacy_update']);
        self::assertSame('Приток', $legacyRow['operation_type_label']);
        // Фильтр по чужой статье молча не применяется, как на странице.
        self::assertCount(2, $names('?category='.Uuid::uuid4()->toString()));
    }

    public function testPagesByFiftyClampedToLastAndOtherCompanyNeverLeaks(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $category = $this->em()->find(CashflowCategory::class, '44444444-4444-4444-4444-444444444404');
        for ($i = 0; $i < 49; ++$i) {
            $this->em()->persist(new CashTransactionAutoRule(Uuid::uuid4()->toString(), $company, sprintf('Массовое правило %02d', $i), CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category));
        }
        $otherOwner = UserBuilder::aUser()->withIndex(14011)->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(14011)->withOwner($otherOwner)->build();
        $otherCategory = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($otherCompany)->build();
        foreach ([$otherOwner, $otherCompany, $otherCategory, new CashTransactionAutoRule(Uuid::uuid4()->toString(), $otherCompany, 'Чужое правило', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $otherCategory)] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $user, $company);

        $first = $this->getJson($client, self::URL);
        self::assertSame(51, $first['total']);
        self::assertCount(50, $first['items']);
        self::assertCount(1, $this->getJson($client, self::URL.'?page=2')['items']);
        $clamped = $this->getJson($client, self::URL.'?page=999');
        self::assertSame(2, $clamped['page']);
        self::assertCount(1, $clamped['items']);
        self::assertSame(1, $this->getJson($client, self::URL.'?page=abc')['page']);
        self::assertSame(1, $this->getJson($client, self::URL.'?page=-3')['page']);
        self::assertNotContains('Чужое правило', array_column($this->getJson($client, self::URL.'?status=all&page=2')['items'], 'name'));
        self::assertNotContains('Чужое правило', array_column($this->getJson($client, self::URL.'?status=all&q=Чужое')['items'], 'name'));
    }

    public function testEmptyCompanyAndInvalidPeriod(): void
    {
        $client = static::createClient();
        $owner = UserBuilder::aUser()->withIndex(14020)->build();
        $company = CompanyBuilder::aCompany()->withIndex(14020)->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $body = $this->getJson($client, self::URL);
        self::assertSame([], $body['items']);
        self::assertFalse($body['has_any_rule']);

        self::assertSame(['code' => 'invalid_filter', 'message' => 'Укажите дату в формате ГГГГ-ММ-ДД.'], $this->error($client, self::URL.'?from=2026-13-01', 422));
        self::assertSame(['code' => 'invalid_filter', 'message' => 'Начальная дата периода позже конечной.'], $this->error($client, self::URL.'?from=2026-02-01&to=2026-01-01', 422));
    }

    public function testQueryCountDoesNotGrowWithRules(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $this->login($client, $user, $company);
        $this->countQueries($client); // первый запрос собирает и INSERT-ы фикстур — не замер
        $before = $this->countQueries($client);

        $company = $this->em()->find(Company::class, $company->getId());
        self::assertInstanceOf(Company::class, $company);
        for ($i = 0; $i < 5; ++$i) {
            $counterparty = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid4()->toString())->withCompany($company)->withName('Продавец '.$i)->build();
            $category = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid4()->toString())->withCompany($company)->withName('Статья '.$i)->build();
            $rule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $company, 'Ещё правило '.$i, CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
            $rule->setCounterparty($counterparty);
            $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'продавец '.$i));
            $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::COUNTERPARTY, operator: CashTransactionAutoRuleConditionOperator::EQUAL, counterparty: $counterparty));
            foreach ([$counterparty, $category, $rule] as $entity) {
                $this->em()->persist($entity);
            }
        }
        $this->em()->flush();
        $this->em()->clear();

        self::assertSame($before, $this->countQueries($client), 'Условия и назначения строк грузятся пачкой, без запроса на правило.');
    }

    private function countQueries(KernelBrowser $client): int
    {
        $client->enableProfiler();
        $client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    /** @return array{0: User, 1: Company} */
    private function fixtures(): array
    {
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withId('44444444-4444-4444-4444-444444444404')->withCompany($company)->withName('Маркетинг')->build();
        $counterparty = CounterpartyBuilder::aCounterparty()->withId('55555555-5555-5555-5555-555555555503')->withCompany($company)->withName('ООО Ромашка')->build();
        foreach ([$user, $company, $category, $counterparty] as $entity) {
            $this->em()->persist($entity);
        }

        // created_at хранится с точностью до секунды — порядок доопределяется по id.
        $ads = new CashTransactionAutoRule(self::ADS, $company, 'Реклама Яндекса', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $ads->setCounterparty($counterparty);
        $ads->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'Яндекс Директ'));
        $ads->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::COUNTERPARTY_NAME, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'яндекс'));
        $rent = new CashTransactionAutoRule('66666666-6666-6666-6666-666666666602', $company, 'Аренда офиса', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $rent->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'за аренду помещения'));
        $disabled = new CashTransactionAutoRule('66666666-6666-6666-6666-666666666603', $company, 'Старое правило', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $disabled->disable();
        foreach ([$ads, $rent, $disabled] as $rule) {
            $this->em()->persist($rule);
        }
        $this->em()->flush();

        return [$user, $company];
    }
}
