<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * Поиск, фильтр по статусу и пагинация списка автоправил.
 */
final class CashTransactionAutoRuleSearchTest extends WebTestCaseBase
{
    private const ADS_RULE = 'Реклама Яндекса';
    private const RENT_RULE = 'Аренда офиса';
    private const DISABLED_RULE = 'Старое правило';

    public function testSearchMatchesRuleName(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();

        self::assertSame([self::ADS_RULE], $this->names($this->open($client, $user, $company, '?q=реклама')));
    }

    public function testQualityNumbersOpenScopedOperationListForSelectedPeriod(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $tx = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($company)->withMoneyAccount($account)->build();
        $tx->setDescription('Оплата рекламы');
        $this->em()->persist($account);
        $this->em()->persist($tx);
        $this->em()->persist(new AuditLog((string) $company->getId(), CashTransaction::class, (string) $tx->getId(), AuditLogAction::UPDATE, [
            'autoRules' => ['cashflowCategory' => ['id' => '66666666-6666-6666-6666-666666666601', 'revision' => 1]],
            'changes' => ['cashflowCategory' => ['before' => null, 'after' => 'маркетинг']],
        ], createdAt: new \DateTimeImmutable('2026-01-04')));
        $otherOwner = UserBuilder::aUser()->withIndex(14011)->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(14011)->withOwner($otherOwner)->build();
        $otherCategory = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($otherCompany)->build();
        $otherRule = $this->rule($otherCompany, $otherCategory, 'Чужое правило', Uuid::uuid7()->toString());
        foreach ([$otherOwner, $otherCompany, $otherCategory, $otherRule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $crawler = $this->open($client, $user, $company, '?q=реклама&from=2026-01-01&to=2026-01-31');
        self::assertStringContainsString('Учёт конфликтов начнётся при первой обработке операции.', $crawler->text());
        $this->em()->getConnection()->insert('cash_auto_rule_observation', ['company_id' => $company->getId(), 'started_at' => '2026-03-09 14:45:00']);
        $crawler = $client->reload();
        self::assertStringContainsString('Конфликты учитываются с 09.03.2026.', $crawler->text());
        $count = $crawler->filter('a[aria-label="Назначенные операции, версия 1"]');
        self::assertSame('1', $count->text());
        $client->click($count->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.page-title', self::ADS_RULE);
        self::assertSelectorTextContains('.container-xl.mt-3', '01.01.2026');
        self::assertSelectorExists('a[href*="from=2026-01-01"]');
        self::assertSelectorTextContains('tbody', 'Оплата рекламы');
        self::assertSelectorExists(sprintf('tbody a[href$="/%s"]', $tx->getId()));

        $client->request('GET', '/cash-transaction-auto-rules/'.$otherRule->getId().'/quality/1/assigned?from=2026-01-01&to=2026-01-31');
        self::assertResponseStatusCodeSame(404);
    }

    public function testCompanyQualityLinksToOperationsWithSamePaymentFilters(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withOccurredAt(new \DateTimeImmutable('2026-01-15'))->build()->setDescription('Операция из отчёта');
        $this->em()->persist($account);
        $this->em()->persist($tx);
        $this->em()->flush();
        $this->open($client, $user, $company, '?from=2026-01-01&to=2026-01-31');
        $client->clickLink('Качество');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#coverage-title', 'Покрытие по дате платежа');
        self::assertSelectorTextContains('#evaluation-title', 'Расчёты за период');
        $link = $client->getCrawler()->filter('a[href*="/quality/operations/eligible"]')->link();
        $client->click($link);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody', 'Операция из отчёта');
        self::assertSelectorExists('a[href*="from=2026-01-01"]');
    }

    public function testSearchMatchesConditionValue(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();

        // «аренд» лежит только в условии правила, в названии этого слова нет.
        self::assertSame([self::RENT_RULE], $this->names($this->open($client, $user, $company, '?q=за+аренду+помещения')));
    }

    public function testSearchMatchesCounterpartyName(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();

        self::assertSame([self::ADS_RULE], $this->names($this->open($client, $user, $company, '?q=ромашка')));
    }

    public function testSearchIsCaseInsensitiveAndDoesNotSplitRuleIntoDuplicates(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();

        // У правила два условия, и оба подходят под запрос — строка должна остаться одна.
        $crawler = $this->open($client, $user, $company, '?q=ЯНДЕКС');
        self::assertSame([self::ADS_RULE], $this->names($crawler));

        // Счётчик берётся из COUNT пагинации: join размножил бы строки в подсчёте,
        // даже если гидратация схлопнула бы их в одну сущность.
        self::assertSame('Показано с 1 по 1 из 1', preg_replace('/\s+/u', ' ', trim($crawler->filter('.card-footer .vf-pager-caption')->text())));
    }

    public function testUnderscoreInQueryIsNotASingleCharacterWildcard(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();

        self::assertSame([], $this->names($this->open($client, $user, $company, '?q=%5F')));
    }

    public function testSearchSurvivesApplyingFilters(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();

        $crawler = $this->open($client, $user, $company, '?q=реклама');
        $client->submit($crawler->filter('#auto-rule-filters-offcanvas form')->form());

        self::assertResponseIsSuccessful();
        self::assertSame([self::ADS_RULE], $this->names($client->getCrawler()));
    }

    public function testLikeWildcardsInQueryAreNotTreatedAsPattern(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();

        self::assertSame([], $this->names($this->open($client, $user, $company, '?q=%25')));
    }

    public function testDisabledRulesAreHiddenByDefaultAndShownByFilter(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();

        self::assertSame([self::ADS_RULE, self::RENT_RULE], $this->names($this->open($client, $user, $company, '')));
        self::assertSame([self::DISABLED_RULE], $this->names($this->open($client, $user, $company, '?status=disabled')));
        self::assertSame(
            [self::ADS_RULE, self::RENT_RULE, self::DISABLED_RULE],
            $this->names($this->open($client, $user, $company, '?status=all')),
        );
    }

    public function testCategoryFilterIsTreePickerAndGroupIncludesChildrenOnRequest(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $marketing = $this->em()->getRepository(CashflowCategory::class)->findOneBy(['company' => $company]);
        self::assertInstanceOf(CashflowCategory::class, $marketing);
        $group = CashflowCategoryBuilder::aCashflowCategory()->withId('44444444-4444-4444-4444-444444444405')->withCompany($company)->withName('Расходы')->build();
        $this->em()->persist($group);
        $marketing->setParent($group);
        $this->em()->flush();
        $groupId = '44444444-4444-4444-4444-444444444405';

        // Старая ссылка без флажка — точное совпадение: на саму группу правил нет.
        self::assertSame([], $this->names($this->open($client, $user, $company, '?category='.$groupId)));

        $crawler = $this->open($client, $user, $company, '?category='.$groupId.'&includeChildren=1');
        self::assertSame([self::ADS_RULE, self::RENT_RULE], $this->names($crawler));

        $picker = $crawler->filter('#auto-rule-filters-offcanvas [data-dds-picker]');
        self::assertCount(1, $picker);
        self::assertSame('any', $picker->attr('data-pick'));
        self::assertSame('Все статьи', $picker->attr('data-all-label'));
        self::assertSame($groupId, $picker->filter('select[name="category"] option[selected]')->attr('value'));
        $children = $picker->filter('input[name="includeChildren"]');
        self::assertSame('1', $children->attr('value'));
        self::assertNull($children->attr('disabled'));
        $tree = json_decode((string) $picker->attr('data-tree'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([['id' => $groupId, 'name' => 'Расходы', 'children' => [['id' => (string) $marketing->getId(), 'name' => 'Маркетинг', 'flow' => 'both']]]], $tree);
    }

    public function testRowReadsAsConditionsAndAssignment(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $rule = $this->em()->find(CashTransactionAutoRule::class, '66666666-6666-6666-6666-666666666601');
        self::assertInstanceOf(CashTransactionAutoRule::class, $rule);
        $rule->setOperationType(CashTransactionAutoRuleOperationType::OUTFLOW);
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DATE,
            operator: CashTransactionAutoRuleConditionOperator::BETWEEN,
            value: '2026-01-01',
            valueTo: '2026-01-31',
        ));
        $this->em()->flush();

        $crawler = $this->open($client, $user, $company, '');

        // Колонки — правило, назначение, три показателя качества, приоритет, меню: страница помещается в экран.
        self::assertSame(['Правило', 'Назначает', 'Назначено', 'Исправлено', 'Конфликты', 'Приоритет', ''], array_map('trim', $crawler->filter('thead th')->extract(['_text'])));
        $row = $crawler->filter('tbody tr')->first();
        $rule = (string) preg_replace('/\s+/u', ' ', $row->filter('td')->eq(0)->text());
        self::assertStringContainsString('Отток', $rule);
        self::assertStringContainsString('Назначение содержит «Яндекс Директ»', $rule);
        self::assertStringContainsString('Название контрагента содержит «яндекс»', $rule);
        self::assertStringContainsString('Дата от 01.01.2026 до 31.01.2026', $rule);
        $assignment = $row->filter('td')->eq(1);
        self::assertStringContainsString('Маркетинг', $assignment->text());
        self::assertSame('ООО Ромашка', $assignment->filter('[title]')->attr('title'), 'Длинное название обрезается вёрсткой, полное — в подсказке.');
        self::assertStringNotContainsString('Безопасное заполнение', $crawler->filter('tbody')->text());
    }

    public function testQueryCountDoesNotGrowWithRules(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $this->countQueries($client); // первый запрос собирает и INSERT-ы фикстур — не замер
        $before = $this->countQueries($client);

        // Запрос клиента отсоединил фикстуры — компания нужна управляемой.
        $company = $this->em()->find(Company::class, $company->getId());
        self::assertInstanceOf(Company::class, $company);
        $category = $this->em()->getRepository(CashflowCategory::class)->findOneBy(['company' => $company]);
        self::assertInstanceOf(CashflowCategory::class, $category);
        for ($i = 0; $i < 5; ++$i) {
            $counterparty = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid4()->toString())->withCompany($company)->withName('Продавец '.$i)->build();
            // У каждого правила своя статья: предупреждение о статье читает её вложенные.
            $ownCategory = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid4()->toString())->withCompany($company)->withName('Статья '.$i)->build();
            $this->em()->persist($ownCategory);
            $rule = $this->rule($company, $ownCategory, 'Ещё правило '.$i, Uuid::uuid4()->toString());
            $rule->setCounterparty($counterparty);
            $rule->addCondition(new CashTransactionAutoRuleCondition(
                field: CashTransactionAutoRuleConditionField::DESCRIPTION,
                operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
                value: 'продавец '.$i,
            ));
            // Условие с контрагентом: его название показывается в строке и тоже грузится пачкой.
            $rule->addCondition(new CashTransactionAutoRuleCondition(
                field: CashTransactionAutoRuleConditionField::COUNTERPARTY,
                operator: CashTransactionAutoRuleConditionOperator::EQUAL,
                counterparty: $counterparty,
            ));
            $this->em()->persist($counterparty);
            $this->em()->persist($rule);
        }
        $this->em()->flush();
        $this->em()->clear();

        self::assertSame($before, $this->countQueries($client), 'Условия и назначения строк грузятся пачкой, без запроса на правило.');
    }

    public function testListIsPaginatedByFiftyRules(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures();
        $category = $this->em()->getRepository(CashflowCategory::class)->findOneBy(['company' => $company]);

        for ($i = 0; $i < 50; ++$i) {
            $this->em()->persist(new CashTransactionAutoRule(
                Uuid::uuid4()->toString(),
                $company,
                sprintf('Массовое правило %02d', $i),
                CashTransactionAutoRuleAction::FILL,
                CashTransactionAutoRuleOperationType::ANY,
                $category,
            ));
        }
        $this->em()->flush();

        self::assertCount(50, $this->names($this->open($client, $user, $company, '')));
        self::assertCount(2, $this->names($this->open($client, $user, $company, '?page=2')));

        // Страница вне диапазона прижимается к последней, а не показывает пустой
        // список рядом со счётчиком «найдено 52».
        self::assertCount(2, $this->names($this->open($client, $user, $company, '?page=999')));
        self::assertCount(50, $this->names($this->open($client, $user, $company, '?page=-3')));
        self::assertCount(50, $this->names($this->open($client, $user, $company, '?page=abc')));
    }

    private function countQueries(KernelBrowser $client): int
    {
        $client->enableProfiler();
        $client->request('GET', '/cash-transaction-auto-rules/');
        self::assertResponseIsSuccessful();
        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    private function open(KernelBrowser $client, User $user, Company $company, string $query): Crawler
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', '/cash-transaction-auto-rules/'.$query);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /** @return list<string> */
    private function names(Crawler $crawler): array
    {
        return array_values(array_map(
            static fn (string $text): string => trim($text),
            $crawler->filter('tbody tr td:first-child .auto-rule-table__name')->extract(['_text']),
        ));
    }

    /** @return array{0: User, 1: Company} */
    private function fixtures(): array
    {
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()
            ->withId('44444444-4444-4444-4444-444444444404')
            ->withCompany($company)
            ->withName('Маркетинг')
            ->build();
        $counterparty = CounterpartyBuilder::aCounterparty()
            ->withId('55555555-5555-5555-5555-555555555503')
            ->withCompany($company)
            ->withName('ООО Ромашка')
            ->build();

        foreach ([$user, $company, $category, $counterparty] as $entity) {
            $this->em()->persist($entity);
        }

        // Правила создаются в одну секунду, а created_at хранится с точностью до
        // секунды, поэтому порядок доопределяется по id — задаём их явно.
        $ads = $this->rule($company, $category, self::ADS_RULE, '66666666-6666-6666-6666-666666666601');
        $ads->setCounterparty($counterparty);
        $ads->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: 'Яндекс Директ',
        ));
        $ads->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::COUNTERPARTY_NAME,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: 'яндекс',
        ));

        $rent = $this->rule($company, $category, self::RENT_RULE, '66666666-6666-6666-6666-666666666602');
        $rent->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: 'за аренду помещения',
        ));

        $disabled = $this->rule($company, $category, self::DISABLED_RULE, '66666666-6666-6666-6666-666666666603');
        $disabled->disable();

        foreach ([$ads, $rent, $disabled] as $rule) {
            $this->em()->persist($rule);
        }
        $this->em()->flush();

        return [$user, $company];
    }

    private function rule(
        Company $company,
        CashflowCategory $category,
        string $name,
        string $id,
    ): CashTransactionAutoRule {
        return new CashTransactionAutoRule(
            $id,
            $company,
            $name,
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            $category,
        );
    }
}
