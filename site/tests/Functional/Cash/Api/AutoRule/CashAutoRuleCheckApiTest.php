<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api\AutoRule;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\MessageHandler\ApplyAutoRulesForTransactionHandler;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Shared\Entity\AuditLog;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Profiler\Profile;

/** GET /api/cash/auto-rules/{id}/check: проверка правила на операциях периода. */
final class CashAutoRuleCheckApiTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDisabledRuleIsCheckedAsEnabledReadOnlyAndCompanyScoped(bool $disabled): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName('Расчётный')->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($company)->withName('Аренда')->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $company, 'Правило аренды', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        if ($disabled) {
            $rule->disable();
        }
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'аренд'));
        $today = new \DateTimeImmutable('today');
        $entities = [$user, $company, $account, $category, $rule];
        for ($i = 1; $i <= 11; ++$i) {
            $entities[] = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build()->setOccurredAt($today)->setDescription('Оплата аренды '.$i);
        }
        $entities[] = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build()->setOccurredAt($today)->setDescription('Комиссия банка');
        $otherUser = UserBuilder::aUser()->withIndex(2)->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($otherUser)->build();
        $otherAccount = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($otherCompany)->build();
        $otherCategory = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($otherCompany)->build();
        $otherRule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $otherCompany, 'Чужое', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $otherCategory);
        $entities = [...$entities, $otherUser, $otherCompany, $otherAccount, $otherCategory, $otherRule];
        $entities[] = CashTransactionBuilder::aCashTransaction()->forCompany($otherCompany)->withMoneyAccount($otherAccount)->build()->setOccurredAt($today)->setDescription('Оплата аренды другой компании');
        foreach ($entities as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $audit = $this->em()->getRepository(AuditLog::class)->count([]);
        $this->login($client, $user, $company);
        $this->em()->clear();
        $day = $today->format('Y-m-d');

        $client->enableProfiler();
        $body = $this->getJson($client, sprintf('/api/cash/auto-rules/%s/check?dateFrom=%s&dateTo=%s&limit=5', $rule->getId(), $day, $day));
        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $sql = implode("\n", array_column(array_merge(...array_values($collector->getQueries())), 'sql'));
        self::assertDoesNotMatchRegularExpression('/FROM "cashflow_categories" \w+ WHERE \w+\.parent_id =/i', $sql, 'Дерево статей — одним запросом, без запроса на родителя.');

        self::assertSame(['date_from' => $day, 'date_to' => $day, 'limit' => 10], $body['filter'], 'Лимит зажат снизу до 10, как на странице.');
        self::assertSame(['scanned' => 12, 'matched' => 11, 'would_change' => 11, 'no_change' => 0, 'skipped' => 0, 'conflicts' => 0], $body['summary']);
        self::assertSame(['cashflowCategory' => 11, 'projectDirection' => 0, 'responsibilityCenterId' => 0, 'counterparty' => 0], array_column($body['changes_by_field'], 'count', 'field'));
        self::assertSame([['label' => 'Аренда', 'matched' => 11, 'would_change' => 11, 'conflicts' => 0, 'skipped' => 0]], array_map(
            static fn (array $row): array => array_diff_key($row, ['key' => true]),
            $body['breakdowns']['by_category'],
        ));
        self::assertCount(1, $body['breakdowns']['by_month']);
        self::assertTrue($body['all_rub']);
        self::assertSame(12, $body['preview']['scanned']);
        self::assertSame($disabled ? ['Правило выключено. Доступен только предпросмотр.'] : [], array_column($body['alerts'], 'message'));
        self::assertSame($disabled ? 'disabled' : 'automatic', $body['rule']['mode']);

        self::assertCount(10, $body['rows']);
        $row = $body['rows'][0];
        self::assertSame('Расчётный', $row['transaction']['account_name']);
        self::assertSame($day, $row['transaction']['occurred_at']);
        self::assertStringStartsWith('Оплата аренды', (string) $row['transaction']['description']);
        self::assertSame([['field' => 'cashflowCategory', 'label' => 'Статья', 'from' => 'Не задано', 'to' => 'Аренда']], $row['plan']['changes']);
        self::assertNull($row['plan']['category_issue']);
        self::assertSame([['field' => 'cashflowCategory', 'text' => 'Статья — правило «Правило аренды»', 'conflict' => false]], $row['fields']);
        if ($disabled) {
            self::assertSame(['code' => 'rule_disabled', 'label' => 'Правило выключено'], array_intersect_key($row['status'], ['code' => 1, 'label' => 1]));
        } else {
            self::assertSame(['code' => 'winner', 'label' => 'Победитель', 'tone' => 'success', 'notes' => []], $row['status']);
            self::assertFalse($row['muted']);
        }
        self::assertStringNotContainsString('другой компании', (string) $client->getResponse()->getContent());

        // Чужое правило — 404, неверный период и лимит — 422 с текстом фильтра.
        self::assertSame(['code' => 'not_found', 'message' => 'Не найдено.'], $this->error($client, sprintf('/api/cash/auto-rules/%s/check', $otherRule->getId()), 404));
        self::assertSame(['code' => 'invalid_filter', 'message' => 'Укажите даты в формате ГГГГ-ММ-ДД.'], $this->error($client, sprintf('/api/cash/auto-rules/%s/check?dateFrom=invalid', $rule->getId()), 422));
        self::assertSame(['code' => 'invalid_filter', 'message' => 'Начальная дата не может быть позже конечной.'], $this->error($client, sprintf('/api/cash/auto-rules/%s/check?dateFrom=%s&dateTo=2020-01-01', $rule->getId(), $day), 422));
        self::assertSame(['code' => 'invalid_filter', 'message' => 'Лимит должен быть целым положительным числом.'], $this->error($client, sprintf('/api/cash/auto-rules/%s/check?limit=-1', $rule->getId()), 422));

        $this->em()->clear();
        self::assertSame($audit, $this->em()->getRepository(AuditLog::class)->count([]));
        self::assertSame(0, $this->em()->getRepository(CashTransaction::class)->count(['cashflowCategory' => $category->getId()]));
        self::assertSame(!$disabled, $this->em()->find(CashTransactionAutoRule::class, $rule->getId())?->isActive());
    }

    public function testPreviewStreamsSeveralBatchesWithoutRetainingTransactionsInFormEntityManager(): void
    {
        static::createClient();
        $user = UserBuilder::aUser()->withIndex(870)->build();
        $company = CompanyBuilder::aCompany()->withIndex(870)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $today = new \DateTimeImmutable('today');
        foreach ([$user, $company, $account] as $entity) {
            $this->em()->persist($entity);
        }
        for ($i = 0; $i < 205; ++$i) {
            $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build();
            $tx->setOccurredAt($today);
            $this->em()->persist($tx);
        }
        $this->em()->flush();
        $this->em()->clear();
        $company = $this->em()->find($company::class, $company->getId());
        self::assertNotNull($company);
        $repository = static::getContainer()->get(CashTransactionRepository::class);
        $count = 0;
        foreach ($repository->iterateForAutoRulePreview($company, $today, $today) as $operation) {
            self::assertSame($company->getId(), $operation->getCompany()->getId());
            ++$count;
        }
        self::assertSame(205, $count);
        self::assertTrue($this->em()->contains($company));
        self::assertEmpty($this->em()->getUnitOfWork()->getIdentityMap()[CashTransaction::class] ?? []);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAllocationAutoRulePreview(bool $group): void
    {
        $client = static::createClient();

        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()
            ->withCompany($company)
            ->withName('Продажи')
            ->build();
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Продажа компьютеров');
        $center = new FinancialResponsibilityCenter(
            (string) $company->getId(),
            'CFO_KRASNODAR',
            'Краснодар',
        );
        $pair = new FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center);
        $rule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Продажи Краснодар',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            $category,
        );
        $rule->setProjectDirection($project)->setResponsibilityCenterId($center->getId());
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: 'компьютер',
        ));
        $transaction = CashTransactionBuilder::aCashTransaction()
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->withCashflowCategory($category)
            ->build();
        $transaction
            ->setOccurredAt(new \DateTimeImmutable('today'))
            ->setDescription('Продажа компьютера');

        foreach ([$user, $company, $account, $category, $project, $center, $pair, $rule, $transaction] as $entity) {
            $this->em()->persist($entity);
        }
        if ($group) {
            $this->em()->persist((new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Дочерний'))->setParent($project));
        }
        $this->em()->flush();

        $this->login($client, $user, $company);
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $body = $this->getJson($client, sprintf('/api/cash/auto-rules/%s/check?dateFrom=%s&dateTo=%s&limit=10', $rule->getId(), $today, $today));

        if ($group) {
            self::assertSame('PROJECT_GROUP', $body['rows'][0]['plan']['pair_issue']['code'] ?? null);
            self::assertSame([], $body['rows'][0]['plan']['changes']);

            return;
        }

        self::assertSame([
            ['projectDirection', 'Проект', 'Не задано', 'Продажа компьютеров'],
            ['responsibilityCenterId', 'ЦФО', 'Не задано', 'Краснодар'],
        ], array_map(static fn (array $change): array => [$change['field'], $change['label'], $change['from'], $change['to']], $body['rows'][0]['plan']['changes']));
        self::assertCount(1, $body['breakdowns']['by_responsibility_center'], 'Разбивка по итоговому ЦФО.');
        self::assertStringNotContainsString('PAIR_', (string) $client->getResponse()->getContent());

        $this->em()->clear();
        $reloaded = $this->em()->find(CashTransaction::class, $transaction->getId());
        self::assertInstanceOf(CashTransaction::class, $reloaded);
        self::assertNull($reloaded->getProjectDirection());
        self::assertNull($reloaded->getResponsibilityCenterId());

        // Окно «Автоправило» в списке операций — тот же план.
        $client->request('GET', sprintf('/api/cash/transactions/%s/auto-rule', $transaction->getId()));
        self::assertResponseIsSuccessful();
        $preview = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('found', $preview['status']);
        self::assertSame([
            ['label' => 'Проект', 'from' => 'Не задано', 'to' => 'Продажа компьютеров'],
            ['label' => 'ЦФО', 'from' => 'Не задано', 'to' => 'Краснодар'],
        ], array_map(static fn (array $change): array => array_intersect_key($change, array_flip(['label', 'from', 'to'])), $preview['changes']));
        self::assertSame(['projectDirection', 'responsibilityCenterId'], array_column($preview['changes'], 'field'));

        $handler = static::getContainer()->get(ApplyAutoRulesForTransactionHandler::class);
        $handler(new ApplyAutoRulesForTransaction((string) $transaction->getId(), (string) $company->getId(), new \DateTimeImmutable()));
        $applied = $this->em()->find(CashTransaction::class, $transaction->getId());
        self::assertInstanceOf(CashTransaction::class, $applied);
        self::assertSame($project->getId(), $applied->getProjectDirection()?->getId());
        self::assertSame($center->getId(), $applied->getResponsibilityCenterId());
        self::assertSame($category->getId(), $applied->getCashflowCategory()?->getId());
    }
}
