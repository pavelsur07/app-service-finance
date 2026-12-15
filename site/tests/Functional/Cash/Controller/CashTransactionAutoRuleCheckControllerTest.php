<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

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

final class CashTransactionAutoRuleCheckControllerTest extends WebTestCaseBase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testPreviewIsCompanyScopedExactAndReadOnly(bool $disabled): void
    {
        $client = static::createClient();

        $user = UserBuilder::aUser()->withIndex(1)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId('33333333-3333-3333-3333-333333333301')
            ->forCompany($company)
            ->build();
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
        if ($disabled) {
            $rule->disable();
        }
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            field: CashTransactionAutoRuleConditionField::DESCRIPTION,
            operator: CashTransactionAutoRuleConditionOperator::CONTAINS,
            value: 'аренд',
        ));
        $today = new \DateTimeImmutable('today');
        $matchingTransaction = CashTransactionBuilder::aCashTransaction()
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->build();
        $matchingTransaction->setOccurredAt($today)->setDescription('Оплата аренды');
        $matchingTransactions = [$matchingTransaction];
        for ($index = 2; $index <= 11; ++$index) {
            $transaction = CashTransactionBuilder::aCashTransaction()
                ->forCompany($company)
                ->withMoneyAccount($account)
                ->build();
            $transaction->setOccurredAt($today)->setDescription(sprintf('Оплата аренды %d', $index));
            $matchingTransactions[] = $transaction;
        }
        $otherTransaction = CashTransactionBuilder::aCashTransaction()
            ->forCompany($company)
            ->withMoneyAccount($account)
            ->build();
        $otherTransaction->setOccurredAt($today)->setDescription('Комиссия банка');

        $otherUser = UserBuilder::aUser()->withIndex(2)->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($otherUser)->build();
        $otherAccount = MoneyAccountBuilder::aMoneyAccount()
            ->withId('33333333-3333-3333-3333-333333333302')
            ->forCompany($otherCompany)
            ->build();
        $otherCompanyTransaction = CashTransactionBuilder::aCashTransaction()
            ->forCompany($otherCompany)
            ->withMoneyAccount($otherAccount)
            ->build();
        $otherCompanyTransaction->setOccurredAt($today)->setDescription('Оплата аренды другой компании');

        foreach ([
            $user,
            $company,
            $account,
            $category,
            $rule,
            ...$matchingTransactions,
            $otherTransaction,
            $otherUser,
            $otherCompany,
            $otherAccount,
            $otherCompanyTransaction,
        ] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $auditCountBefore = $this->em()->getRepository(AuditLog::class)->count([]);

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $this->em()->clear();
        $client->enableProfiler();
        $client->request('GET', sprintf(
            '/cash-transaction-auto-rules/%s/check?dateFrom=%s&dateTo=%s&limit=10',
            $rule->getId(),
            $today->format('Y-m-d'),
            $today->format('Y-m-d'),
        ));

        self::assertResponseIsSuccessful();
        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $queries = array_merge(...array_values($collector->getQueries()));
        self::assertDoesNotMatchRegularExpression('/FROM "cashflow_categories" \w+ WHERE \w+\.parent_id =/i', implode("\n", array_column($queries, 'sql')));
        self::assertSelectorExists('.auto-rule-preview-summary[data-scanned="12"][data-matched="11"][data-would-change="11"][data-conflicts="0"]');
        self::assertSelectorCount(10, '.auto-rule-preview-plan');
        self::assertSelectorTextContains('.auto-rule-preview-plan', 'Статья: Не задано → Аренда');
        self::assertSelectorTextNotContains('body', 'Оплата аренды другой компании');
        self::assertSame($auditCountBefore, $this->em()->getRepository(AuditLog::class)->count([]));

        $client->request('GET', sprintf(
            '/cash-transaction-auto-rules/%s/check?dateFrom=invalid&dateTo=%s&limit=10',
            $rule->getId(),
            $today->format('Y-m-d'),
        ));

        self::assertResponseStatusCodeSame(400);
        self::assertSelectorExists('.alert.alert-danger');
        self::assertSame($auditCountBefore, $this->em()->getRepository(AuditLog::class)->count([]));

        $this->em()->clear();
        $reloadedTransaction = $this->em()->find(CashTransaction::class, $matchingTransaction->getId());
        self::assertNull($reloadedTransaction?->getCashflowCategory());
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

    public function testPreviewShowsAtomicProjectAndResponsibilityCenterPlanWithoutMutation(): void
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
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $client->request('GET', sprintf(
            '/cash-transaction-auto-rules/%s/check?dateFrom=%s&dateTo=%s&limit=10',
            $rule->getId(),
            (new \DateTimeImmutable('today'))->format('Y-m-d'),
            (new \DateTimeImmutable('today'))->format('Y-m-d'),
        ));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.auto-rule-preview-plan', 'Проект: Не задано → Продажа компьютеров');
        self::assertSelectorTextContains('.auto-rule-preview-plan', 'ЦФО: Не задано → Краснодар');
        self::assertSelectorTextContains('body', 'По итоговому ЦФО');
        self::assertSelectorTextNotContains('body', 'PAIR_');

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
