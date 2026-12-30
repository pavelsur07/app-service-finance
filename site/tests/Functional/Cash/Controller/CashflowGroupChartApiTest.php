<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Application\Category\ApplyCashflowCoreTemplateAction;
use App\Cash\Application\Category\EnsureCashflowSystemCategoriesAction;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\ConsolidationMembershipBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Cash\CashImportApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Экран «Эталон группы» у статей ДДС (cashflow-group-chart, этап 3). */
final class CashflowGroupChartApiTest extends WebTestCaseBase
{
    use CashImportApi;

    private const string URL = '/api/cash/cashflow-group-chart';
    private const HEAD = '0193eeee-0000-7000-8000-0000000003a1';
    private const MEMBER = '0193eeee-0000-7000-8000-0000000003a2';

    private KernelBrowser $client;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->owner = UserBuilder::aUser()->asCompanyOwner()->build();
        $this->em()->persist($this->owner);
        $head = CompanyBuilder::aCompany()->withId(self::HEAD)->withName('Головная')->withOwner($this->owner)->build();
        $member = CompanyBuilder::aCompany()->withId(self::MEMBER)->withName('Дочерняя')->withOwner($this->owner)->build();
        $this->em()->persist($head);
        $this->em()->persist($member);
        $this->em()->persist(ConsolidationMembershipBuilder::aMembership()->forCompany(self::HEAD)->withHead(self::HEAD)->build());
        $this->em()->persist(ConsolidationMembershipBuilder::aMembership()->forCompany(self::MEMBER)->withHead(self::HEAD)->build());
        $this->em()->flush();
        self::getContainer()->get(EnsureCashflowSystemCategoriesAction::class)(self::HEAD);
        self::getContainer()->get(EnsureCashflowSystemCategoriesAction::class)(self::MEMBER);
        self::getContainer()->get(ApplyCashflowCoreTemplateAction::class)(self::HEAD);
        $this->em()->flush();
        $this->em()->clear();
    }

    public function testMemberSeesHeadPlanAndAppliesIt(): void
    {
        $this->login($this->owner);

        $plan = $this->ok($this->client, 'GET', self::URL);
        self::assertSame(['head', 'Головная', false], [$plan['source'], $plan['headName'], $plan['empty']]);
        self::assertStringContainsString('OP_OUT_RENT', implode(' ', $plan['create']));

        $result = $this->ok($this->client, 'POST', self::URL.'/apply');
        self::assertSame(\count($plan['create']), $result['created']);
        self::assertSame(37, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM cashflow_categories WHERE company_id = ? AND group_code IS NOT NULL', [self::MEMBER]));
        $plan = $this->ok($this->client, 'GET', self::URL);
        self::assertSame([true, [], []], [$plan['empty'], $plan['conflicts'], $plan['unmatched']]);
        self::assertSame(['bound' => 0, 'created' => 0, 'conflicts' => 0], $this->ok($this->client, 'POST', self::URL.'/apply'));
    }

    public function testSyncedTreeStillListsUnmatchedCategory(): void
    {
        $this->login($this->owner);
        $this->ok($this->client, 'POST', self::URL.'/apply');
        $own = $this->category(self::MEMBER, 'Своя статья');

        $plan = $this->ok($this->client, 'GET', self::URL);

        self::assertTrue($plan['empty']);
        self::assertSame([$own], array_column($plan['unmatched'], 'id'));
    }

    public function testManualBindFromUnmatchedList(): void
    {
        $premises = $this->category(self::MEMBER, 'Помещение');
        $this->login($this->owner);
        $plan = $this->ok($this->client, 'GET', self::URL);
        self::assertSame([$premises], array_column($plan['unmatched'], 'id'));
        self::assertContains('OP_OUT_RENT', array_column($plan['freeCodes'], 'code'));

        $this->ok($this->client, 'POST', $this->bindUrl($premises), ['code' => 'OP_OUT_RENT']);
        self::assertSame('OP_OUT_RENT', $this->db()->fetchOne('SELECT group_code FROM cashflow_categories WHERE id = ?', [$premises]));

        $error = $this->fails($this->client, 422, 'cashflow_group_code_refused', 'POST', $this->bindUrl($premises), ['code' => 'OP_OUT_SALARY']);
        self::assertStringContainsString('уже есть код', $error['message']);
        $this->fails($this->client, 422, 'validation_failed', 'POST', $this->bindUrl($premises), ['code' => '']);
        self::assertSame('OP_OUT_RENT', $this->db()->fetchOne('SELECT group_code FROM cashflow_categories WHERE id = ?', [$premises]));
    }

    public function testCannotBindForeignCategoryOrSkipCsrf(): void
    {
        $foreign = $this->category(self::HEAD, 'Чужая');
        $own = $this->category(self::MEMBER, 'Помещение');
        $this->login($this->owner);

        $this->fails($this->client, 404, 'not_found', 'POST', $this->bindUrl($foreign), ['code' => 'OP_OUT_RENT']);
        $this->client->jsonRequest('POST', $this->bindUrl($own), ['code' => 'OP_OUT_RENT']);
        self::assertResponseStatusCodeSame(403);
        $this->client->jsonRequest('POST', self::URL.'/apply');
        self::assertResponseStatusCodeSame(403);

        self::assertNull($this->db()->fetchOne('SELECT group_code FROM cashflow_categories WHERE id = ?', [$foreign]));
        self::assertNull($this->db()->fetchOne('SELECT group_code FROM cashflow_categories WHERE id = ?', [$own]));
    }

    public function testPageOfAnotherCompanyWritesNothing(): void
    {
        $this->login($this->owner);
        $count = fn (): int => (int) $this->db()->fetchOne('SELECT COUNT(*) FROM cashflow_categories WHERE company_id = ?', [self::MEMBER]);
        $before = $count();

        // План открыли для головной, затем в соседней вкладке выбрали дочернюю.
        foreach ([self::URL.'/apply', '/api/cash/cashflow-categories/import/apply'] as $url) {
            $this->client->jsonRequest('POST', $url, [], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'cash_api'), 'HTTP_X_PAGE_COMPANY' => self::HEAD]);
            self::assertResponseStatusCodeSame(409);
            self::assertStringContainsString('company_changed', (string) $this->client->getResponse()->getContent());
        }
        self::assertSame($before, $count());
    }

    public function testReadOnlyMemberSeesPlanButCannotChange(): void
    {
        $premises = $this->category(self::MEMBER, 'Помещение');
        $reader = UserBuilder::aUser()->withIndex(531)->withRoles(['ROLE_COMPANY_USER'])->build();
        $company = $this->em()->find(Company::class, self::MEMBER);
        \assert($company instanceof Company);
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Чтение', ['finance' => 'read'], $company);
        $member = CompanyMemberBuilder::aMember()->withId(Uuid::uuid7()->toString())->withCompany($company)->withUser($reader)->withRole(CompanyMember::ROLE_OPERATOR)->withAccessRole($role)->build();
        foreach ([$reader, $role, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($reader);

        self::assertNotSame([], $this->ok($this->client, 'GET', self::URL)['create']);
        $this->fails($this->client, 403, 'access_denied', 'POST', self::URL.'/apply');
        $this->fails($this->client, 403, 'access_denied', 'POST', $this->bindUrl($premises), ['code' => 'OP_OUT_RENT']);
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM cashflow_categories WHERE company_id = ? AND group_code IS NOT NULL', [self::MEMBER]));
    }

    private function login(User $user): void
    {
        $this->client->loginUser($user);
        $this->setClientSessionValue($this->client, 'active_company_id', self::MEMBER);
    }

    private function bindUrl(string $id): string
    {
        return sprintf('/api/cash/cashflow-categories/%s/group-code', $id);
    }

    /** Несистемная статья без кода под «Операционной деятельностью». */
    private function category(string $companyId, string $name): string
    {
        $company = $this->em()->find(Company::class, $companyId);
        \assert($company instanceof Company);
        $parent = $this->em()->getRepository(CashflowCategory::class)->findOneBy(['company' => $company, 'systemCode' => CashflowCategory::CODE_OPERATING]);
        \assert($parent instanceof CashflowCategory);
        $category = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName($name)->setParent($parent);
        $category->syncFlowKindWithParent();
        $this->em()->persist($category);
        $this->em()->flush();
        $this->em()->clear();

        return (string) $category->getId();
    }

    private function db(): \Doctrine\DBAL\Connection
    {
        return $this->em()->getConnection();
    }
}
