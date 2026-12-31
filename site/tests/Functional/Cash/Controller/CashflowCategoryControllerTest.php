<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Cash\CashImportApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CashflowCategoryControllerTest extends WebTestCaseBase
{
    use CashImportApi;

    public function testPagesMountIslandForOwnCompanyOnly(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->persistCompany();
        $category = $this->category('11111111-1111-4111-8111-111111111111', $company, 'Аренда');
        $otherUser = UserBuilder::aUser()->withIndex(702)->asCompanyOwner()->build();
        $other = CompanyBuilder::aCompany()->withIndex(702)->withOwner($otherUser)->build();
        $this->em()->persist($otherUser);
        $this->em()->persist($other);
        $foreign = $this->category('22222222-2222-4222-8222-222222222222', $other, 'Чужая');
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        foreach ([
            ['/cashflow-categories/', 'index', null, ''],
            ['/cashflow-categories/new?parent='.$category->getId(), 'new', null, $category->getId()],
            ['/cashflow-categories/'.$category->getId().'/edit', 'edit', $category->getId(), ''],
            ['/cashflow-categories/import', 'import', null, ''],
            ['/cashflow-categories/group-chart', 'group-chart', null, ''],
        ] as [$url, $page, $id, $parent]) {
            $island = $client->request('GET', $url)->filter('[data-island="cashflow-categories"]');
            self::assertResponseIsSuccessful();
            $props = json_decode((string) $island->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame([$page, $id, $parent, true, $company->getId()], [$island->attr('data-page'), $props['id'], $props['parent'], $props['canWrite'], $props['companyId']]);
        }
        $client->request('GET', '/cashflow-categories/'.$foreign->getId().'/edit');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function usageProvider(): iterable
    {
        yield 'операция' => ['transaction', 'По статье 1 операция ДДС.'];
        yield 'разбивка операции' => ['split', 'По статье 1 операция ДДС.'];
        yield 'платёж в плане' => ['plan', 'По статье 1 платёж в платёжном календаре.'];
        yield 'правило автокатегоризации' => ['rule', 'По статье 1 правило автокатегоризации.'];
    }

    #[DataProvider('usageProvider')]
    public function testDeletingCategoryInUseKeepsItAndShowsReason(string $usage, string $reason): void
    {
        $client = static::createClient();
        [$user, $company] = $this->persistCompany();
        $category = $this->category('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $company, 'Аренда');
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $this->em()->persist($account);

        match ($usage) {
            'transaction' => $this->em()->persist(
                CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withCashflowCategory($category)->build(),
            ),
            'split' => $this->persistSplit(
                CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build(),
                $category,
            ),
            'plan' => $this->em()->persist(
                new PaymentPlan('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', $company, $category, new \DateTimeImmutable('2026-10-29'), '100.00'),
            ),
            'rule' => $this->em()->persist(
                new CashTransactionAutoRule('cccccccc-cccc-4ccc-8ccc-cccccccccccc', $company, 'Аренда', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category),
            ),
            default => throw new \LogicException($usage),
        };
        $this->em()->flush();
        $this->em()->clear();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $url = '/api/cash/cashflow-categories/'.$category->getId();
        self::assertStringContainsString($reason, $this->ok($client, 'GET', $url)['blockedReason']);
        self::assertStringContainsString($reason, $this->fails($client, 422, 'cashflow_category_in_use', 'DELETE', $url)['message']);
        $this->em()->clear();
        self::assertNotNull($this->em()->find(CashflowCategory::class, $category->getId()));
    }

    public function testDeletingCategoryWithGroupCodeKeepsItAndShowsReason(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->persistCompany();
        $category = $this->category('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeee1', $company, 'Аренда');
        $category->assignGroupCode('OP_OUT_RENT');
        $this->em()->flush();
        $this->em()->clear();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $error = $this->fails($client, 422, 'domain_rule_violated', 'DELETE', '/api/cash/cashflow-categories/'.$category->getId());

        self::assertStringContainsString('базового дерева', $error['message']);
        $this->em()->clear();
        self::assertNotNull($this->em()->find(CashflowCategory::class, $category->getId()));
    }

    /** @return array{User, Company} */
    private function persistCompany(): array
    {
        $user = UserBuilder::aUser()->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);

        return [$user, $company];
    }

    private function category(
        string $id,
        Company $company,
        string $name,
        ?CashflowCategory $parent = null,
    ): CashflowCategory {
        $category = (new CashflowCategory($id, $company))
            ->setName($name)
            ->setParent($parent);
        $this->em()->persist($category);

        return $category;
    }

    private function persistSplit(CashTransaction $transaction, CashflowCategory $category): void
    {
        $this->em()->persist($transaction);
        $this->em()->persist(new CashTransactionSplit($transaction, $category, '100.00', CashTransactionSplitSource::MANUAL));
    }
}
