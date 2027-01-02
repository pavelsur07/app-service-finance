<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api\AutoRule;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/**
 * Форма правила в JSON API: значения и варианты GET /form, проверка той же Symfony-формой
 * (POST /preview) и сохранение по подписи (POST /save).
 */
final class CashAutoRuleFormApiTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    private const FORM = '/api/cash/auto-rules/form';
    private const PREVIEW = '/api/cash/auto-rules/preview';
    private const SAVE = '/api/cash/auto-rules/save';

    public function testNewFormValuesOptionsAndAccess(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($user)->build();
        [$group, $rent] = $this->tree($company);
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName('Расчётный')->build();
        $projects = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Продажи');
        $wholesale = (new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Опт'))->setParent($projects);
        $projects->getChildren()->add($wholesale);
        $center = new FinancialResponsibilityCenter((string) $company->getId(), 'CFO_SOUTH', 'Краснодар');
        $foreignCenter = new FinancialResponsibilityCenter((string) $otherCompany->getId(), 'CFO_FOREIGN', 'Ростов');
        $foreignAccount = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->withIndex(2)->forCompany($otherCompany)->build();
        $foreignTransaction = CashTransactionBuilder::aCashTransaction()->forCompany($otherCompany)->withMoneyAccount($foreignAccount)->build();
        foreach ([$user, $company, $otherCompany, $account, $projects, $wholesale, $center, $foreignCenter, $foreignAccount, $foreignTransaction] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $user, $company);

        $form = $this->getJson($client, self::FORM);

        self::assertSame([null, 'Новое автоправило', true], [$form['rule_id'], $form['title'], $form['can_write']]);
        self::assertSame(['', 'automatic', 'FILL', 'ANY', 2, null, []], [
            $form['values']['name'], $form['values']['mode'], $form['values']['action'], $form['values']['operation_type'],
            $form['values']['comparison_version'], $form['values']['cashflow_category_id'], $form['values']['conditions'],
        ]);
        self::assertNull($form['source_transaction']);
        $options = $form['options'];
        self::assertSame(['FILL'], array_column($options['actions'], 'value'), 'UPDATE — только у правил, где он уже выбран.');
        self::assertSame(['OUTFLOW', 'INFLOW', 'ANY'], array_column($options['operation_types'], 'value'));
        self::assertSame([['value' => 1, 'label' => 'Прежнее (версия 1)'], ['value' => 2, 'label' => 'С нормализацией (версия 2)']], $options['comparison_versions']);
        self::assertSame(['disabled', 'suggest', 'automatic'], array_column($options['modes'], 'value'));
        $categories = array_column($options['categories'], null, 'id');
        self::assertSame(['level' => 1, 'parent_id' => null, 'flow' => 'out', 'disabled' => true], array_intersect_key($categories[$group->getId()], ['level' => 1, 'parent_id' => 1, 'flow' => 1, 'disabled' => 1]));
        self::assertSame(['level' => 2, 'parent_id' => $group->getId(), 'flow' => 'out', 'disabled' => false], array_intersect_key($categories[$rent->getId()], ['level' => 1, 'parent_id' => 1, 'flow' => 1, 'disabled' => 1]));
        $projectOptions = array_column($options['projects'], null, 'id');
        self::assertTrue($projectOptions[$projects->getId()]['disabled']);
        self::assertSame([$projects->getId(), false], [$projectOptions[$wholesale->getId()]['parent_id'], $projectOptions[$wholesale->getId()]['disabled']]);
        self::assertSame([['value' => $center->getId(), 'label' => 'Краснодар [CFO_SOUTH]']], $options['responsibility_centers']);
        self::assertSame([['value' => $account->getId(), 'label' => sprintf('Расчётный (%s)', $account->getCurrency())]], $options['money_accounts']);
        $fields = array_column($options['fields'], null, 'value');
        self::assertSame('Назначение платежа', $fields['DESCRIPTION']['label']);
        self::assertSame(['CONTAINS', 'NOT_CONTAINS', 'EQUAL'], $fields['DESCRIPTION']['legacy_operators']);
        self::assertSame([], $fields['MERCHANT_NAME']['legacy_operators']);
        self::assertContains('ANY_PHRASE', $fields['MERCHANT_NAME']['normalized_operators']);
        $operators = array_column($options['operators'], null, 'value');
        self::assertSame(['value' => 'EMPTY', 'label' => 'Пусто', 'valueless' => true, 'phrase_list' => false], $operators['EMPTY']);
        self::assertTrue($operators['ANY_PHRASE']['phrase_list']);
        self::assertSame('Содержит', $operators['CONTAINS']['label']);
        self::assertSame('Обязательное', array_column($options['groups'], 'label', 'value')['REQUIRED']);
        self::assertSame('Название автоправила', $form['labels']['name']['label']);
        self::assertSame('Выберите статью', $form['labels']['cashflowCategory']['placeholder']);
        self::assertSame('Для выбранного проекта укажите совместимый ЦФО.', $form['labels']['responsibilityCenterId']['help']);
        self::assertSame('Значение до', $form['condition_labels']['valueTo']['label']);

        foreach (['?fromTransaction='.$foreignTransaction->getId(), '?fromTransaction=bad'] as $query) {
            self::assertSame(['code' => 'not_found', 'message' => 'Операция не найдена.'], $this->error($client, self::FORM.$query, 404));
        }
        self::assertSame(['code' => 'not_found', 'message' => 'Кандидат уже недоступен. Обновите список предложений.'], $this->error($client, self::FORM.'?candidate='.Uuid::uuid7()->toString(), 404));
        self::assertSame('not_found', $this->error($client, self::FORM.'?id='.Uuid::uuid7()->toString(), 404)['code']);
        self::assertSame('not_found', $this->error($client, self::FORM.'?id=bad', 404)['code']);

        // Чужие ЦФО и счёт в JSON отсекает та же форма: варианты строятся только по компании.
        $foreign = ['name' => 'Чужие ссылки', 'cashflow_category_id' => $rent->getId(), 'responsibility_center_id' => $foreignCenter->getId(),
            'conditions' => [['group' => 'REQUIRED', 'field' => 'MONEY_ACCOUNT', 'operator' => 'EQUAL', 'money_account_id' => $foreignAccount->getId()]]] + $form['values'];
        $this->send($client, 'POST', self::PREVIEW, ['values' => $foreign]);
        self::assertResponseStatusCodeSame(422);
        $fields = json_decode((string) $client->getResponse()->getContent(), true)['error']['fields'];
        self::assertArrayHasKey('responsibilityCenterId', $fields);
        self::assertArrayHasKey('conditions.0.moneyAccount', $fields);

        $this->login($client, $this->member($company, 14301, ''), $company);
        self::assertSame('access_denied', $this->error($client, self::FORM.'?fromTransaction='.$foreignTransaction->getId(), 403)['code']);
        self::assertSame('access_denied', $this->error($client, self::FORM.'?candidate='.Uuid::uuid7()->toString(), 403)['code']);
        $this->login($client, $this->member($company, 14302, 'read'), $company);
        self::assertFalse($this->getJson($client, self::FORM)['can_write']);
        $this->send($client, 'POST', self::PREVIEW, ['values' => $form['values']]);
        self::assertResponseStatusCodeSame(403);
        $this->send($client, 'POST', self::SAVE, ['values' => $form['values']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testRuleFromTransactionIsPreviewedSavedOnceAndRepeatsByToken(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Аренда')->build();
        $counterparty = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('ООО Ромашка')->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName('Расчётный счёт')->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withDirection(CashDirection::OUTFLOW)->withCashflowCategory($category)->build();
        $transaction->setCounterparty($counterparty);
        $transaction->setDescription('Оплата по счету №1423 от 12.03.2026 за аренду');
        foreach ([$user, $company, $category, $counterparty, $account, $transaction] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $user, $company);

        $form = $this->getJson($client, self::FORM.'?fromTransaction='.$transaction->getId());

        $values = $form['values'];
        self::assertSame(['ООО Ромашка → Аренда', 'OUTFLOW', $category->getId()], [$values['name'], $values['operation_type'], $values['cashflow_category_id']]);
        self::assertSame(['COUNTERPARTY', 'EQUAL', $counterparty->getId()], [$values['conditions'][0]['field'], $values['conditions'][0]['operator'], $values['conditions'][0]['counterparty_id']]);
        self::assertSame([['value' => $counterparty->getId(), 'label' => 'ООО Ромашка']], $form['counterparties']);
        self::assertSame(
            ['Расчётный счёт', 'OUTFLOW', 'ООО Ромашка', 'Оплата по счету №1423 от 12.03.2026 за аренду'],
            [$form['source_transaction']['account_name'], $form['source_transaction']['direction'], $form['source_transaction']['counterparty_name'], $form['source_transaction']['description']],
        );

        $missing = $values;
        $missing['conditions'][0]['counterparty_id'] = null;
        $error = $this->send($client, 'POST', self::PREVIEW, ['values' => $missing]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['validation_failed', 'Выберите контрагента.'], [$error['error']['code'], $error['error']['fields']['conditions.0.counterparty'] ?? null]);

        $checked = $this->send($client, 'POST', self::PREVIEW, ['values' => $values]);
        self::assertResponseIsSuccessful();
        self::assertTrue(Uuid::isValid($checked['draft_id']));
        self::assertNotSame('', $checked['confirmation']);
        self::assertSame(['Подтвердить и включить', false], [$checked['confirm_label'], $checked['opposite_direction']]);
        self::assertIsInt($checked['preview']['scanned']);
        self::assertIsArray($checked['preview']['diagnostics']);
        $rules = fn (): int => (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_transaction_auto_rule WHERE company_id = ?', [$company->getId()]);
        self::assertSame(0, $rules(), 'Проверка ничего не сохраняет.');

        $save = ['draft_id' => $checked['draft_id'], 'confirmation' => $checked['confirmation'], 'values' => $values];
        $this->send($client, 'POST', self::SAVE, $save, token: false);
        self::assertResponseStatusCodeSame(403);
        foreach (['первый раз', 'повтор той же подписи — успех без записи'] as $attempt) {
            self::assertSame(['ok' => true], $this->send($client, 'POST', self::SAVE, $save), $attempt);
        }
        self::assertSame(1, $rules());
        $this->em()->clear();
        $saved = $this->em()->find(CashTransactionAutoRule::class, $checked['draft_id']);
        self::assertInstanceOf(CashTransactionAutoRule::class, $saved);
        self::assertSame('ООО Ромашка → Аренда', $saved->getName());

        $changed = $save;
        $changed['values']['priority'] = 999;
        $stale = $this->send($client, 'POST', self::SAVE, $changed);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['code' => 'confirmation_failed', 'message' => 'Форма изменилась или проверка не найдена. Повторите проверку.'], $stale['error']);
        self::assertSame(1, $rules());
    }

    public function testValidationErrorsAreKeyedByFormFieldPath(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        [, $rent] = $this->tree($company);
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Продажи');
        $otherProject = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Сервис');
        $center = new FinancialResponsibilityCenter((string) $company->getId(), 'CFO_SOUTH', 'Краснодар');
        foreach ([$user, $company, $project, $otherProject, $center] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->persist(new FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center));
        $this->em()->flush();
        $this->login($client, $user, $company);
        $values = ['name' => 'Аренда', 'cashflow_category_id' => $rent->getId(), 'operation_type' => 'OUTFLOW', 'conditions' => [self::condition('DESCRIPTION', 'CONTAINS', 'аренд')]] + $this->getJson($client, self::FORM)['values'];

        $fields = $this->invalid($client, ['name' => '', 'cashflow_category_id' => null, 'conditions' => [self::condition('INN', 'CONTAINS', '123')]] + $values);
        self::assertSame('Укажите название автоправила.', $fields['name']);
        self::assertSame('Выберите статью ДДС.', $fields['cashflowCategory']);
        self::assertSame('ИНН должен содержать 10 или 12 цифр.', $fields['conditions.0.value']);
        self::assertStringContainsString('Условие повторяется', $this->invalid($client, ['conditions' => [self::condition('DESCRIPTION', 'CONTAINS', 'аренд'), self::condition('DESCRIPTION', 'CONTAINS', 'аренд')]] + $values)['conditions']);
        self::assertSame('Добавьте хотя бы одно условие.', $this->invalid($client, ['conditions' => []] + $values)['conditions']);
        self::assertSame('Выбранная пара проекта и ЦФО недоступна для автоправила.', $this->invalid($client, ['project_direction_id' => $otherProject->getId(), 'responsibility_center_id' => $center->getId()] + $values)['responsibilityCenterId']);
        self::assertArrayHasKey('action', $this->invalid($client, ['action' => 'UPDATE'] + $values), 'UPDATE нельзя выбрать новому правилу.');
        $paired = $this->send($client, 'POST', self::PREVIEW, ['values' => ['project_direction_id' => $project->getId(), 'responsibility_center_id' => $center->getId()] + $values]);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('confirmation', $paired);

        $opposite = $this->send($client, 'POST', self::PREVIEW, ['values' => ['operation_type' => 'INFLOW'] + $values]);
        self::assertResponseIsSuccessful();
        self::assertTrue($opposite['opposite_direction'], 'Приток со статьёй оттока — предупреждение.');

        $grouped = ['name' => 'Группы рекламы', 'mode' => 'suggest', 'conditions' => [
            self::condition('DESCRIPTION', 'CONTAINS', 'Яндекс'),
            self::condition('DESCRIPTION', 'ANY_PHRASE', "Директ\nРеклама", 'ALTERNATIVE'),
            self::condition('DESCRIPTION', 'CONTAINS', 'возврат', 'EXCLUSION'),
        ]] + $values;
        $checked = $this->send($client, 'POST', self::PREVIEW, ['values' => $grouped]);
        self::assertSame('Подтвердить и сохранить', $checked['confirm_label']);
        self::assertSame(['ok' => true], $this->send($client, 'POST', self::SAVE, ['draft_id' => $checked['draft_id'], 'confirmation' => $checked['confirmation'], 'values' => $grouped]));
        $this->em()->clear();
        $saved = $this->em()->find(CashTransactionAutoRule::class, $checked['draft_id']);
        self::assertInstanceOf(CashTransactionAutoRule::class, $saved);
        self::assertSame([CashTransactionAutoRuleMode::SUGGEST, 2], [$saved->getMode(), $saved->getComparisonVersion()->value]);
        $conditions = $saved->getConditions()->toArray();
        self::assertEqualsCanonicalizing(['REQUIRED', 'ALTERNATIVE', 'EXCLUSION'], array_map(static fn (CashTransactionAutoRuleCondition $condition): string => $condition->getGroup()->value, $conditions));
        self::assertContains("Директ\nРеклама", array_map(static fn (CashTransactionAutoRuleCondition $condition): ?string => $condition->getValue(), $conditions));
        self::assertSame('Предлагать статью', array_column($this->getJson($client, '/api/cash/auto-rules?status=all')['items'], 'mode_label', 'name')['Группы рекламы']);
    }

    public function testEditKeepsSavedRuleLiveUntilConfirmationAndRejectsChangedInputOrRuleSet(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        [$group, $rent] = $this->tree($company);
        $rule = $this->rule($company, 'Аренда', $rent, 'аренда');
        $other = $this->rule($company, 'Связь', $rent, 'интернет');
        foreach ([$user, $company, $rule, $other] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $colleague = $this->member($company, 14311, 'write');
        $this->login($client, $user, $company);

        $form = $this->getJson($client, self::FORM.'?id='.$rule->getId());
        self::assertSame([$rule->getId(), 'Изменить автоправило'], [$form['rule_id'], $form['title']]);
        $values = $form['values'];
        $values['conditions'][0]['value'] = 'ремонт';
        $checked = $this->send($client, 'POST', self::PREVIEW, ['rule_id' => $rule->getId(), 'values' => $values]);
        self::assertSame($rule->getId(), $checked['draft_id']);
        self::assertSame('аренда', $this->firstValue($rule), 'Сохранённое правило не меняется до подтверждения.');
        $save = ['rule_id' => $rule->getId(), 'draft_id' => $checked['draft_id'], 'confirmation' => $checked['confirmation'], 'values' => $values];
        self::assertStringContainsString('Повторите проверку', $this->send($client, 'POST', self::SAVE, ['values' => ['priority' => 999] + $values] + $save)['error']['message']);
        self::assertSame(1, $this->reload($rule)->getRevision());

        // Второй финансист подтверждает свою редакцию другого активного правила.
        $this->login($client, $colleague, $company);
        $otherValues = ['priority' => 999] + $this->getJson($client, self::FORM.'?id='.$other->getId())['values'];
        $otherChecked = $this->send($client, 'POST', self::PREVIEW, ['rule_id' => $other->getId(), 'values' => $otherValues]);
        self::assertSame(['ok' => true], $this->send($client, 'POST', self::SAVE, ['rule_id' => $other->getId(), 'confirmation' => $otherChecked['confirmation'], 'values' => $otherValues]));
        self::assertSame(2, $this->reload($other)->getRevision());

        $this->login($client, $user, $company);
        $stale = $this->send($client, 'POST', self::SAVE, $save);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('confirmation_failed', $stale['error']['code']);
        self::assertStringStartsWith('Набор или версия правил изменились', $stale['error']['message']);
        self::assertSame('аренда', $this->firstValue($rule));

        $checked = $this->send($client, 'POST', self::PREVIEW, ['rule_id' => $rule->getId(), 'values' => $values]);
        $save['confirmation'] = $checked['confirmation'];
        foreach (['первый раз', 'повтор'] as $attempt) {
            self::assertSame(['ok' => true], $this->send($client, 'POST', self::SAVE, $save), $attempt);
        }
        $stored = $this->reload($rule);
        self::assertSame([2, 'ремонт'], [$stored->getRevision(), $this->firstValue($stored)]);

        self::assertSame('not_found', $this->send($client, 'POST', self::PREVIEW, ['rule_id' => Uuid::uuid7()->toString(), 'values' => $values])['error']['code']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['code' => 'not_found', 'message' => 'Предложение для этой редакции уже недоступно.'], $this->error($client, self::FORM.'?id='.$rule->getId().'&exclusion='.Uuid::uuid7()->toString(), 404));
        unset($group);
    }

    public function testDisabledLegacyRuleOpensAutomaticKeepsGroupArticleAndArchivedCenter(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        [$group, $rent] = $this->tree($company);
        $center = new FinancialResponsibilityCenter((string) $company->getId(), 'CFO_OLD', 'Склад');
        $center->archive();
        $disabled = $this->rule($company, 'Отключённое', $rent, 'аренда', CashTransactionAutoRuleAction::UPDATE);
        $disabled->setResponsibilityCenterId($center->getId());
        $disabled->disable();
        $grouped = $this->rule($company, 'Группа', $group, 'расход');
        foreach ([$user, $company, $center, $disabled, $grouped] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $user, $company);

        $form = $this->getJson($client, self::FORM.'?id='.$disabled->getId());
        self::assertSame(['automatic', 'UPDATE', $center->getId()], [$form['values']['mode'], $form['values']['action'], $form['values']['responsibility_center_id']]);
        self::assertSame(['FILL', 'UPDATE'], array_column($form['options']['actions'], 'value'));
        self::assertSame([['value' => $center->getId(), 'label' => 'Склад [CFO_OLD] — архив, только сохранение']], $form['options']['responsibility_centers']);
        $checked = $this->send($client, 'POST', self::PREVIEW, ['rule_id' => $disabled->getId(), 'values' => $form['values']]);
        self::assertSame('Подтвердить и включить', $checked['confirm_label']);
        self::assertSame(['ok' => true], $this->send($client, 'POST', self::SAVE, ['rule_id' => $disabled->getId(), 'confirmation' => $checked['confirmation'], 'values' => $form['values']]));
        $enabled = $this->reload($disabled);
        self::assertTrue($enabled->isActive());
        self::assertNull($enabled->getDisabledAt());

        $form = $this->getJson($client, self::FORM.'?id='.$grouped->getId());
        self::assertFalse(array_column($form['options']['categories'], 'disabled', 'id')[$group->getId()], 'Сохранённая статья-группа остаётся выбранной.');
        self::assertSame($group->getId(), $form['values']['cashflow_category_id']);
        self::assertSame('Выберите статью ДДС без вложенных статей.', $this->invalid($client, $form['values'], $grouped->getId())['cashflowCategory']);
    }

    public function testAllocationAutoRuleGroupRejectedForNewButNotUnchangedRule(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        [, $rent] = $this->tree($company);
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Группа');
        $center = new FinancialResponsibilityCenter((string) $company->getId(), 'CFO_SOUTH', 'Краснодар');
        $rule = $this->rule($company, 'Аренда', $rent, 'аренда');
        $rule->setProjectDirection($project)->setResponsibilityCenterId($center->getId());
        foreach ([$user, $company, $project, $center, $rule, new FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center), (new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Дочерний'))->setParent($project)] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $user, $company);
        $values = $this->getJson($client, self::FORM.'?id='.$rule->getId())['values'];
        $checked = $this->send($client, 'POST', self::PREVIEW, ['rule_id' => $rule->getId(), 'values' => $values]);
        self::assertSame(['ok' => true], $this->send($client, 'POST', self::SAVE, ['rule_id' => $rule->getId(), 'confirmation' => $checked['confirmation'], 'values' => $values]));
        $fields = $this->invalid($client, ['name' => 'Другое', 'comparison_version' => 2] + $values);
        self::assertStringContainsString('конкретный проект', $fields['projectDirection']);
    }

    public function testEditSavesProjectAndCenterPairAndKeepsRevisionWithoutChanges(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        [, $rent] = $this->tree($company);
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Продажи');
        $center = new FinancialResponsibilityCenter((string) $company->getId(), 'CFO_SOUTH', 'Краснодар');
        $rule = $this->rule($company, 'Аренда', $rent, 'аренда');
        foreach ([$user, $company, $project, $center, $rule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->persist(new FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center));
        $this->em()->flush();
        $this->login($client, $user, $company);

        $values = $this->getJson($client, self::FORM.'?id='.$rule->getId())['values'];
        self::assertSame(1, $values['comparison_version'], 'Сохранённое правило открывается в своей версии сравнения.');
        $checked = $this->send($client, 'POST', self::PREVIEW, ['rule_id' => $rule->getId(), 'values' => $values]);
        self::assertSame(['ok' => true], $this->send($client, 'POST', self::SAVE, ['rule_id' => $rule->getId(), 'confirmation' => $checked['confirmation'], 'values' => $values]));
        self::assertSame(1, $this->reload($rule)->getRevision(), 'Подтверждение без изменений определения не создаёт версию.');

        $paired = ['project_direction_id' => $project->getId(), 'responsibility_center_id' => $center->getId()] + $values;
        $checked = $this->send($client, 'POST', self::PREVIEW, ['rule_id' => $rule->getId(), 'values' => $paired]);
        self::assertSame(['ok' => true], $this->send($client, 'POST', self::SAVE, ['rule_id' => $rule->getId(), 'confirmation' => $checked['confirmation'], 'values' => $paired]));
        $stored = $this->reload($rule);
        self::assertSame([$project->getId(), $center->getId(), 2], [$stored->getProjectDirection()?->getId(), $stored->getResponsibilityCenterId(), $stored->getRevision()]);

        $reopened = $this->getJson($client, self::FORM.'?id='.$rule->getId())['values'];
        self::assertSame([$project->getId(), $center->getId()], [$reopened['project_direction_id'], $reopened['responsibility_center_id']]);
        $row = $this->getJson($client, '/api/cash/auto-rules')['items'][0];
        self::assertSame(['Продажи', ['id' => $center->getId(), 'label' => 'Краснодар [CFO_SOUTH]']], [$row['project']['name'] ?? null, $row['responsibility_center']]);
    }

    public function testLegacyDuplicateConditionsAreFlaggedAndCannotBeConfirmed(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        [, $rent] = $this->tree($company);
        $rule = $this->rule($company, 'HOSTKEY', $rent, 'HOSTKEY');
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'hostkey'));
        foreach ([$user, $company, $rule] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $user, $company);

        self::assertTrue($this->getJson($client, '/api/cash/auto-rules')['items'][0]['duplicate_conditions']);
        $alerts = array_column($this->getJson($client, '/api/cash/auto-rules/'.$rule->getId().'/check')['alerts'], 'message');
        self::assertStringContainsString('без повторяющихся условий', implode(' ', $alerts));
        $values = $this->getJson($client, self::FORM.'?id='.$rule->getId())['values'];
        self::assertStringContainsString('Условие повторяется', $this->invalid($client, $values, $rule->getId())['conditions']);
    }

    /** @return array{0: CashflowCategory, 1: CashflowCategory} группа «Расходы» (отток) и её статья «Аренда» */
    private function tree(Company $company): array
    {
        $group = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $group->setName('Расходы')->setSort(1)->setOperationType(PaymentPlanType::OUTFLOW);
        $rent = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $rent->setName('Аренда')->setSort(2)->setParent($group);
        $group->getChildren()->add($rent);
        $this->em()->persist($group);
        $this->em()->persist($rent);

        return [$group, $rent];
    }

    private function rule(Company $company, string $name, CashflowCategory $category, string $phrase, CashTransactionAutoRuleAction $action = CashTransactionAutoRuleAction::FILL): CashTransactionAutoRule
    {
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, $name, $action, CashTransactionAutoRuleOperationType::ANY, $category);
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: $phrase));

        return $rule;
    }

    /** @return array<string, ?string> */
    private static function condition(string $field, string $operator, string $value, string $group = 'REQUIRED'): array
    {
        return ['group' => $group, 'field' => $field, 'operator' => $operator, 'counterparty_id' => null, 'money_account_id' => null, 'value' => $value, 'value_to' => null];
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, string>
     */
    private function invalid(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, array $values, ?string $ruleId = null): array
    {
        $body = $this->send($client, 'POST', self::PREVIEW, ['rule_id' => $ruleId, 'values' => $values]);
        self::assertResponseStatusCodeSame(422, json_encode($body, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        self::assertSame(['validation_failed', 'Проверьте поля формы.'], [$body['error']['code'], $body['error']['message']]);

        return $body['error']['fields'];
    }

    private function firstValue(CashTransactionAutoRule $rule): ?string
    {
        $condition = $this->reload($rule)->getConditions()->first();
        self::assertInstanceOf(CashTransactionAutoRuleCondition::class, $condition);

        return $condition->getValue();
    }

    private function reload(CashTransactionAutoRule $rule): CashTransactionAutoRule
    {
        $this->em()->clear();
        $fresh = $this->em()->find(CashTransactionAutoRule::class, $rule->getId());
        self::assertInstanceOf(CashTransactionAutoRule::class, $fresh);

        return $fresh;
    }
}
