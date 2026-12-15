<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;

/**
 * Форма автоправила: условие рендерится одной строкой, и прототип для добавления
 * новых условий собирается тем же партиалом.
 *
 * Тест страхует именно рендер: логика показа и скрытия ячеек живёт в Stimulus, а
 * автотестов на JS в проекте нет — ошибка в Twig прототипа иначе всплыла бы только
 * при клике «+ Добавить условие» у пользователя.
 */
final class CashTransactionAutoRuleFormTest extends WebTestCaseBase
{
    public function testEditFormRendersOneRowPerConditionAndRowPrototype(): void
    {
        $client = static::createClient();

        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()
            ->withId('44444444-4444-4444-4444-444444444401')
            ->withCompany($company)
            ->withName('Аренда')
            ->build();

        $rule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Правило аренды',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            $category,
        );
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: 'аренд',
        ));
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::AMOUNT,
            operator: CashTransactionAutoRuleConditionOperator::BETWEEN,
            value: '100',
            valueTo: '200',
        ));

        foreach ([$user, $company, $category, $rule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', sprintf('/cash-transaction-auto-rules/%s/edit', $rule->getId()));

        self::assertResponseIsSuccessful();

        // Одна строка на условие вместо карточки с шестью полями в столбик.
        self::assertCount(2, $crawler->filter('[data-auto-rule-condition].condition-row'));

        // Ячейки строки: поле операции, оператор, полиморфное значение, удаление.
        $firstRow = $crawler->filter('[data-auto-rule-condition]')->first();
        self::assertCount(1, $firstRow->filter('.condition-field-row'));
        self::assertCount(1, $firstRow->filter('.condition-group-row select'));
        self::assertSame('1', $crawler->filter('select[name="cash_transaction_auto_rule[comparisonVersion]"] option[selected]')->attr('value'));
        self::assertSelectorExists('[data-auto-rule-conditions-target="summary"]');
        self::assertCount(1, $firstRow->filter('.condition-operator-cell .condition-operator-row'));
        self::assertCount(1, $firstRow->filter('.condition-value-cell .condition-value-row'));
        self::assertCount(1, $firstRow->filter('.condition-value-cell .condition-value-to-row'));
        self::assertCount(1, $firstRow->filter('.condition-value-cell .condition-counterparty-row'));
        self::assertCount(1, $firstRow->filter('[data-remove-condition]'));

        // Метки выводятся шапкой один раз, а не у каждого поля каждой строки.
        self::assertCount(1, $crawler->filter('.condition-head'));

        // Прототип собран тем же партиалом: добавленное условие не разойдётся с
        // отрендеренным сервером.
        $prototype = $crawler->filter('[data-auto-rule-conditions-prototype-value]')
            ->attr('data-auto-rule-conditions-prototype-value');
        self::assertIsString($prototype);
        self::assertStringContainsString('condition-row', $prototype);
        self::assertStringContainsString('condition-value-cell', $prototype);
        self::assertStringContainsString('data-remove-condition', $prototype);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testGroupedRuleCanBeCheckedAndConfirmed(bool $suggest): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->withName('Реклама')->build();

        foreach ([$user, $company, $category] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $url = '/cash-transaction-auto-rules/new';
        $page = $client->request('GET', $url);
        self::assertSame('2', $page->filter('select[name="cash_transaction_auto_rule[comparisonVersion]"] option[selected]')->attr('value'));
        $form = $page->selectButton('Проверить')->form()->getPhpValues();
        $form['cash_transaction_auto_rule']['name'] = 'Группы рекламы';
        if ($suggest) {
            $form['cash_transaction_auto_rule']['mode'] = 'suggest';
        }
        self::assertSelectorNotExists('select[name="cash_transaction_auto_rule[action]"] option[value="UPDATE"]');
        $form['cash_transaction_auto_rule']['cashflowCategory'] = $category->getId();
        $form['cash_transaction_auto_rule']['comparisonVersion'] = '2';
        $form['cash_transaction_auto_rule']['operationType'] = 'OUTFLOW';
        $form['cash_transaction_auto_rule']['conditions'] = [
            ['group' => 'REQUIRED', 'field' => 'DESCRIPTION', 'operator' => 'CONTAINS', 'value' => 'Яндекс'],
            ['group' => 'ALTERNATIVE', 'field' => 'DESCRIPTION', 'operator' => 'ANY_PHRASE', 'value' => "Директ\nРеклама"],
            ['group' => 'EXCLUSION', 'field' => 'DESCRIPTION', 'operator' => 'CONTAINS', 'value' => 'возврат'],
        ];

        $preview = $client->request('POST', $url, $form);
        self::assertResponseIsSuccessful();
        $confirmation = $preview->selectButton($suggest ? 'Подтвердить и сохранить' : 'Подтвердить и включить')->form()->getPhpValues();
        $client->request('POST', $url, $confirmation);
        self::assertResponseRedirects('/cash-transaction-auto-rules/');

        $saved = $this->em()->getRepository(CashTransactionAutoRule::class)->findOneBy(['name' => 'Группы рекламы', 'company' => $company]);
        self::assertInstanceOf(CashTransactionAutoRule::class, $saved);
        self::assertSame($suggest ? CashTransactionAutoRuleMode::SUGGEST : CashTransactionAutoRuleMode::AUTOMATIC, $saved->getMode());
        self::assertSame(2, $saved->getComparisonVersion()->value);
        $groups = $saved->getConditions()->map(static fn (CashTransactionAutoRuleCondition $condition): string => $condition->getGroup()->value)->toArray();
        self::assertEqualsCanonicalizing(['REQUIRED', 'ALTERNATIVE', 'EXCLUSION'], $groups);
        self::assertContains("Директ\nРеклама", $saved->getConditions()->map(static fn (CashTransactionAutoRuleCondition $condition): ?string => $condition->getValue())->toArray());
        if ($suggest) {
            $client->followRedirect();
            self::assertSelectorTextContains('.auto-rule-list', 'Предлагать статью');
        }
    }

    /**
     * Пустое название — ошибка валидации, а не 500: TextType отдаёт null, а
     * CashTransactionAutoRule::setName() принимает только string.
     */
    public function testEmptyNameIsValidationErrorNotServerError(): void
    {
        $client = static::createClient();

        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()
            ->withId('44444444-4444-4444-4444-444444444402')
            ->withCompany($company)
            ->withName('Аренда')
            ->build();

        foreach ([$user, $company, $category] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', '/cash-transaction-auto-rules/new');
        $client->submit($crawler->selectButton('Проверить')->form(), [
            'cash_transaction_auto_rule[name]' => '',
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Укажите название автоправила.',
            (string) $client->getResponse()->getContent(),
        );
    }

    /**
     * «Статья ДДС» — общий виджет-дерево: группы не выбираются, направление берётся из
     * «Тип операции» («Любое» — без фильтра), выбранная статья доходит до правила.
     */
    public function testCategoryIsTreePickerFilteredByOperationType(): void
    {
        $client = static::createClient();

        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $group = new CashflowCategory('44444444-4444-4444-4444-444444444410', $company);
        $group->setName('Расходы')->setSort(1)->setOperationType(PaymentPlanType::OUTFLOW);
        $rent = new CashflowCategory('44444444-4444-4444-4444-444444444411', $company);
        $rent->setName('Аренда')->setSort(2)->setParent($group);
        $bank = new CashflowCategory('44444444-4444-4444-4444-444444444412', $company);
        $bank->setName('Комиссия банка')->setSort(3)->setParent($group);
        $rule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $company, 'Аренда', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $rent);
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: 'аренд',
        ));
        foreach ([$user, $company, $group, $rent, $bank, $rule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $crawler = $client->request('GET', sprintf('/cash-transaction-auto-rules/%s/edit', $rule->getId()));
        self::assertResponseIsSuccessful();

        $picker = $crawler->filterXPath('//div[@data-dds-picker][.//select[@name="cash_transaction_auto_rule[cashflowCategory]"]]');
        self::assertCount(1, $picker);
        self::assertSame('[name="cash_transaction_auto_rule[operationType]"]', $picker->attr('data-direction-source'));
        self::assertSame(CashTransactionAutoRuleOperationType::INFLOW->value, $picker->attr('data-dir-in-value'));
        self::assertSame(CashTransactionAutoRuleOperationType::OUTFLOW->value, $picker->attr('data-dir-out-value'));
        self::assertSame([[
            'id' => $group->getId(),
            'name' => 'Расходы',
            'children' => [
                ['id' => $rent->getId(), 'name' => 'Аренда', 'flow' => 'out'],
                ['id' => $bank->getId(), 'name' => 'Комиссия банка', 'flow' => 'out'],
            ],
        ]], json_decode((string) $picker->attr('data-tree'), true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame('disabled', $picker->filter(sprintf('option[value="%s"]', $group->getId()))->attr('disabled'));
        // Пустой вариант есть: новое правило не получает статью молча, выбор пустого — ошибка формы.
        self::assertSame('Выберите статью', trim($picker->filter('option[value=""]')->text()));
        self::assertSelectorTextContains('form[name="cash_transaction_auto_rule"]', 'Для сторно');

        $crawler = $client->submit($crawler->selectButton('Проверить')->form(), [
            'cash_transaction_auto_rule[cashflowCategory]' => (string) $bank->getId(),
            'cash_transaction_auto_rule[operationType]' => CashTransactionAutoRuleOperationType::INFLOW->value,
        ]);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form[name="cash_transaction_auto_rule"]', 'Направление правила противоположно направлению статьи');
        self::assertSelectorExists('button[value="confirm"]');
        self::assertSame((string) $bank->getId(), $crawler->filter('select[name="cash_transaction_auto_rule[cashflowCategory]"] option[selected]')->attr('value'));
    }

    /**
     * Статья правила — группа (раньше EntityType её разрешал, или у статьи позже появились
     * дочерние): текущее значение не блокируется, иначе браузер не отправит поле и сохранение
     * упадёт 500 на setCashflowCategory(null).
     */
    public function testRuleWithGroupCategoryStaysEditable(): void
    {
        $client = static::createClient();

        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $group = new CashflowCategory('44444444-4444-4444-4444-444444444420', $company);
        $group->setName('Расходы')->setSort(1);
        $leaf = new CashflowCategory('44444444-4444-4444-4444-444444444421', $company);
        $leaf->setName('Аренда')->setSort(2)->setParent($group);
        $rule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $company, 'Группа', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $group);
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: 'аренд',
        ));
        foreach ([$user, $company, $group, $leaf, $rule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $crawler = $client->request('GET', sprintf('/cash-transaction-auto-rules/%s/edit', $rule->getId()));
        self::assertResponseIsSuccessful();

        $current = $crawler->filter(sprintf('select[name="cash_transaction_auto_rule[cashflowCategory]"] option[value="%s"]', $group->getId()));
        self::assertNull($current->attr('disabled'));
        self::assertSame('selected', $current->attr('selected'));

        $crawler = $client->submit($crawler->selectButton('Проверить')->form());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form[name="cash_transaction_auto_rule"]', 'Выберите статью ДДС без вложенных статей');
        self::assertSelectorNotExists('button[value="confirm"]');
        self::assertSame((string) $group->getId(), $crawler->filter('select[name="cash_transaction_auto_rule[cashflowCategory]"] option[selected]')->attr('value'));
    }

    public function testLegacyDuplicatesAreVisibleAndCannotBeConfirmed(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        foreach (['HOSTKEY', 'hostkey'] as $value) {
            $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: $value));
        }
        foreach ([$user, $company, $category, $rule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $client->request('GET', '/cash-transaction-auto-rules/');
        self::assertSelectorTextContains('.auto-rule-list', 'Повторяются условия');
        $client->request('GET', sprintf('/cash-transaction-auto-rules/%s/check', $rule->getId()));
        self::assertSelectorTextContains('.alert-warning', 'без повторяющихся условий');
        $crawler = $client->request('GET', sprintf('/cash-transaction-auto-rules/%s/edit', $rule->getId()));
        $client->submit($crawler->selectButton('Проверить')->form());
        self::assertSelectorTextContains('form[name="cash_transaction_auto_rule"]', 'Условие повторяется');
        self::assertSelectorNotExists('button[value="confirm"]');
    }

    public function testEmptyCategoryIsValidationErrorNotServerError(): void
    {
        $client = static::createClient();

        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()
            ->withId('44444444-4444-4444-4444-444444444430')
            ->withCompany($company)
            ->withName('Аренда')
            ->build();
        foreach ([$user, $company, $category] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $crawler = $client->request('GET', '/cash-transaction-auto-rules/new');
        self::assertSame('', $crawler->filter('select[name="cash_transaction_auto_rule[cashflowCategory]"] option[selected]')->attr('value') ?? '');
        $client->submit($crawler->selectButton('Проверить')->form(), [
            'cash_transaction_auto_rule[name]' => 'Аренда',
            'cash_transaction_auto_rule[cashflowCategory]' => '',
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Выберите статью ДДС.', (string) $client->getResponse()->getContent());
    }
}
