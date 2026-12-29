<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Routing\RouterInterface;

/**
 * Вкладки «История», «Удалённые» и «Авто-правило применено» — оболочки острова cash-operations-pages:
 * данные остров читает через /api/cash/*.
 */
final class CashOperationsPagesShellTest extends WebTestCaseBase
{
    #[DataProvider('pages')]
    public function testPageIsIslandShell(string $url, string $page, string $title): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seed(9501);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $crawler = $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertPageTitleContains($title);
        self::assertSame($page, $crawler->filter('[data-island="cash-operations-pages"]')->attr('data-page'));
        self::assertCount(1, $crawler->filter('#sidebar-menu.d-lg-flex #navbar-money.show a.active[href="/finance/cash-transactions/"]'));
        $props = $this->props($client);
        self::assertNotSame('', $props['csrfToken']);
        self::assertTrue($props['canWrite']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function pages(): iterable
    {
        yield 'история' => ['/cash/transactions/audit', 'audit', 'История транзакций ДДС'];
        yield 'удалённые' => ['/finance/cash-transactions/deleted', 'deleted', 'Удалённые транзакции ДДС'];
        yield 'автоправила' => ['/finance/cash-transactions/auto-rule-apply', 'auto-rule-apply', 'Пересчёт автоправил ДДС'];
    }

    public function testRulePagePassesOwnReferenceDataAndDefaultPeriod(): void
    {
        $client = static::createClient();
        [$owner, $company, $accountId] = $this->seed(9502);
        $this->seed(9503);
        $category = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($company)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $this->em()->persist($category);
        $this->em()->persist($rule);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', '/finance/cash-transactions/auto-rule-apply');

        $props = $this->props($client);
        $today = new \DateTimeImmutable('today');
        self::assertSame(['from' => $today->format('Y').'-01-01', 'to' => $today->format('Y-m-d')], $props['defaultPeriod']);
        self::assertSame([['id' => $accountId, 'name' => 'Расчётный 9502 · RUB']], $props['accounts']);
        self::assertSame([['id' => $rule->getId(), 'name' => 'HOSTKEY']], $props['rules']);
    }

    public function testReaderGetsReadOnlyShell(): void
    {
        $client = static::createClient();
        [, $company] = $this->seed(9504);
        $reader = UserBuilder::aUser()->withIndex(9505)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Читатель', ['finance' => 'read'], $company);
        foreach ([$reader, $role, CompanyMemberBuilder::aMember()->withCompany($company)->withUser($reader)->withAccessRole($role)->build()] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $reader, $company);

        foreach (self::pages() as [$url]) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertFalse($this->props($client)['canWrite'], $url);
        }
    }

    public function testHtmlPostRoutesAreReplacedByApi(): void
    {
        $routes = static::getContainer()->get(RouterInterface::class)->getRouteCollection();

        self::assertNull($routes->get('cash_transaction_auto_rule_run_preview'));
        self::assertNull($routes->get('cash_transaction_auto_rule_apply_enqueue'));
        foreach (['restore', 'delete', 'refund', 'create_pnl_document'] as $name) {
            self::assertNull($routes->get('cash_transaction_'.$name), $name);
        }
    }

    /** @return array<string, mixed> */
    private function props(KernelBrowser $client): array
    {
        $props = json_decode((string) $client->getCrawler()->filter('[data-island="cash-operations-pages"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);

        return $props;
    }

    /** @return array{0: User, 1: Company, 2: string} */
    private function seed(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $accountId = Uuid::uuid7()->toString();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId($accountId)->forCompany($company)->withName('Расчётный '.$index)->build();
        foreach ([$owner, $company, $account] as $entity) {
            $this->em()->persist($entity);
        }

        return [$owner, $company, $accountId];
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }
}
