<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Routing\RouterInterface;

/**
 * Страница «Операции ДДС» — shell React-острова `cash-transactions`: список читает остров
 * через /api/cash/transactions, страница отдаёт только справочники и токен.
 */
final class CashTransactionPageShellTest extends WebTestCaseBase
{
    public function testPagePassesReferenceDataOfOwnCompanyOnly(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seed(9301);
        [, $foreign] = $this->seed(9302);
        $parent = $this->category($company, '59301000-0000-4000-8000-000000000001', 'Аренда', null);
        $this->category($company, '59301000-0000-4000-8000-000000000002', 'Офис', $parent);
        $this->category($foreign, '59302000-0000-4000-8000-000000000003', 'Чужая статья', null);
        $archived = CounterpartyBuilder::aCounterparty()->withId('49301000-0000-4000-8000-000000000001')->withCompany($company)->withName('Архивный')->withInn(null)->asArchived()->build();
        $active = CounterpartyBuilder::aCounterparty()->withId('49301000-0000-4000-8000-000000000002')->withCompany($company)->withName('Бета')->withInn('7701234567')->build();
        $hidden = CounterpartyBuilder::aCounterparty()->withId('49301000-0000-4000-8000-000000000003')->withCompany($company)->withName('Другой архивный')->asArchived()->build();
        foreach ([$archived, $active, $hidden] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->em()->clear();
        $this->login($client, $owner, $company);

        $crawler = $client->request('GET', '/finance/cash-transactions/?counterpartyId='.$archived->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#sidebar-menu.d-lg-flex #navbar-money.show a.active[href="/finance/cash-transactions/"]'));
        $island = $crawler->filter('[data-island="cash-transactions"]');
        self::assertCount(1, $island);
        self::assertCount(0, $crawler->filter('table.vf-ops-table'), 'Список рисует остров, не Twig.');
        $props = json_decode((string) $island->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);
        self::assertNotSame('', $props['csrfToken']);
        self::assertTrue($props['canWrite']);
        self::assertSame([], $props['projectPairs']);
        self::assertSame([['id' => '39301000-0000-4000-8000-000000000001', 'name' => 'Расчётный 9301']], $props['accounts']);
        self::assertSame([
            ['id' => '59301000-0000-4000-8000-000000000001', 'name' => 'Аренда', 'flow' => 'out', 'level' => 1, 'parentId' => null],
            ['id' => '59301000-0000-4000-8000-000000000002', 'name' => 'Офис', 'flow' => 'out', 'level' => 2, 'parentId' => '59301000-0000-4000-8000-000000000001'],
        ], $props['categories']);
        self::assertContains('USD', $props['currencies']);
        // Выбранный архивный — первым (подпись пилюли), другие архивные — нет.
        self::assertSame([
            ['id' => $archived->getId(), 'label' => 'Архивный', 'hint' => ''],
            ['id' => $active->getId(), 'label' => 'Бета', 'hint' => '7701234567'],
        ], $props['counterparties']);
        self::assertArrayHasKey('reviewOverdueLabel', $props);
    }

    public function testInvalidFilterRedirectsWithMessage(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seed(9303);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', '/finance/cash-transactions/?projectIds=not-a-uuid');

        self::assertResponseRedirects('/finance/cash-transactions/');
    }

    public function testRoutesReplacedByCashApiAreGone(): void
    {
        $routes = static::getContainer()->get(RouterInterface::class)->getRouteCollection();

        foreach (['cash_transaction_bulk_delete', 'cash_category_suggestion_accept', 'cash_category_suggestion_dismiss',
            'cash_transaction_auto_rule_match_one', 'cash_transaction_auto_rule_apply_one', 'cash_transaction_create_from'] as $name) {
            self::assertNull($routes->get($name), $name);
        }
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function seed(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId(sprintf('3%04d000-0000-4000-8000-000000000001', $index))
            ->forCompany($company)
            ->withName('Расчётный '.$index)
            ->build();
        foreach ([$owner, $company, $account] as $entity) {
            $this->em()->persist($entity);
        }

        return [$owner, $company];
    }

    private function category(Company $company, string $id, string $name, ?CashflowCategory $parent): CashflowCategory
    {
        $category = new CashflowCategory($id, $company);
        $category->setName($name);
        $category->setOperationType(PaymentPlanType::OUTFLOW);
        if (null !== $parent) {
            $category->setParent($parent);
        }
        $this->em()->persist($category);

        return $category;
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }
}
