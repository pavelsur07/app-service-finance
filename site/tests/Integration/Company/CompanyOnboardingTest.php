<?php

declare(strict_types=1);

namespace App\Tests\Integration\Company;

use App\Admin\Application\CreateAccountAction;
use App\Balance\Application\CashPreset;
use App\Cash\Application\Category\CashflowCoreTemplateReader;
use App\Cash\Exception\CashflowCoreTemplateException;
use App\Company\Application\CreateCompanyOwnerAccountAction;
use App\Company\Entity\User;
use App\Company\Enum\BusinessProfile;
use App\Company\Event\CompanyCreatedEvent;
use App\Finance\Application\Service\PLCategoryTreeFileReader;
use App\Finance\Infrastructure\Provider\DefaultPLCategoryTreeProvider;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * Сквозная проверка онбординга: что получает новая компания от всех подписчиков
 * `CompanyCreatedEvent`. Путь `/company/new` проверяет `CompanyCreateFlowTest`.
 */
final class CompanyOnboardingTest extends IntegrationTestCase
{
    private const FULL_SETUP = [
        'money_accounts' => 'bank:Основной счет:RUB, cash:Основная:RUB',
        'project' => 'PROJECT_GENERAL:Общий',
        'responsibility_center' => 'CFO_GENERAL:Общий',
        'cashflow_system_categories' => 7,
        // Ядро ДДС: группы:статьи, статьи с описанием, статьи с направлением, связи с ОПиУ, узлы с group_code.
        'cashflow_core' => '7:30:30:30:0:37',
        'pl_categories' => 72,
        'balance_articles' => 34,
        'balance_accounts' => 'ACC_ACQUIRING, ACC_ADVANCES_PAID, ACC_ADVANCES_RECEIVED, ACC_AP_OTHER, ACC_AP_SUPPLIERS, ACC_AR_BUYERS, ACC_AR_OTHER, ACC_AR_OZON, ACC_AR_WB, ACC_CONTRIBUTED, ACC_DEPOSITS, ACC_FIXED_ASSETS, ACC_INTANGIBLES, ACC_INTEREST, ACC_INV_ADJUSTMENT, ACC_INV_FF, ACC_INV_OZON, ACC_INV_TRANSIT, ACC_INV_WAREHOUSE, ACC_INV_WB, ACC_LOANS_GIVEN, ACC_LONG_LOANS, ACC_LONG_OTHER, ACC_MAIN_BANK, ACC_MAIN_REGISTER, ACC_OWNER, ACC_PAYROLL, ACC_RETAINED, ACC_SERVICES, ACC_SHORT_LOANS, ACC_TAX_PAYABLE, ACC_VAT_RECEIVABLE',
        // Правила проводок: ДДС, начисления ОПиУ, автопроведение.
        'balance_rules' => '28:28:off',
        'billing' => 'base:true:14',
    ];

    public function testRegistrationCreatesFullSetup(): void
    {
        $company = (self::getContainer()->get(CreateCompanyOwnerAccountAction::class))($this->newUser(), 'plain-password', 'Onboarding Co', false);

        self::assertSame(self::FULL_SETUP, $this->onboardingOf((string) $company->getId()));
    }

    public function testUniversalProfileGetsUniversalTemplates(): void
    {
        $company = (self::getContainer()->get(CreateCompanyOwnerAccountAction::class))($this->newUser(), 'plain-password', 'Universal Setup Co', false, BusinessProfile::UNIVERSAL);
        $companyId = (string) $company->getId();

        self::assertSame(array_merge(self::FULL_SETUP, ['pl_categories' => 43, 'balance_rules' => '29:22:off', 'balance_articles' => 32, 'balance_accounts' => 'ACC_ACQUIRING, ACC_ADVANCES_PAID, ACC_ADVANCES_RECEIVED, ACC_AP_OTHER, ACC_AP_SUPPLIERS, ACC_AR_BUYERS, ACC_AR_OTHER, ACC_CONTRIBUTED, ACC_DEPOSITS, ACC_FIXED_ASSETS, ACC_INTANGIBLES, ACC_INTEREST, ACC_INV_ADJUSTMENT, ACC_INV_FF, ACC_INV_TRANSIT, ACC_INV_WAREHOUSE, ACC_LOANS_GIVEN, ACC_LONG_LOANS, ACC_LONG_OTHER, ACC_MAIN_BANK, ACC_MAIN_REGISTER, ACC_OWNER, ACC_PAYROLL, ACC_RETAINED, ACC_SERVICES, ACC_SHORT_LOANS, ACC_TAX_PAYABLE, ACC_VAT_RECEIVABLE']), $this->onboardingOf($companyId));
        // Ни одной статьи маркетплейса: ни в ОПиУ, ни в Балансе.
        self::assertSame([], $this->connection->fetchFirstColumn(
            "SELECT code FROM pl_categories WHERE company_id = ? AND (code LIKE '%SPP%' OR code LIKE 'COGS_MP%' OR code ~ '^CM[0-9]' OR code LIKE 'PRODUCT_INFRA%' OR code LIKE 'OPEX_WH%' OR code LIKE 'PROMO%')",
            [$companyId],
        ));
        self::assertSame([], $this->connection->fetchFirstColumn("SELECT code FROM balance_articles WHERE company_id = ? AND code IN ('AR_MARKETPLACES', 'INV_MARKETPLACE')", [$companyId]));
        self::assertSame(['GROSS_MARGIN', 'GROSS_PROFIT'], $this->connection->fetchFirstColumn("SELECT code FROM pl_categories WHERE company_id = ? AND code LIKE 'GROSS%' ORDER BY code", [$companyId]));
    }

    public function testAdminAccountCreationCreatesFullSetup(): void
    {
        $company = (self::getContainer()->get(CreateAccountAction::class))($this->newUser(), 'plain-password', 'Admin Onboarding Co');

        self::assertSame(self::FULL_SETUP, $this->onboardingOf((string) $company->getId()));
    }

    public function testEventCarriesChosenProfile(): void
    {
        $profiles = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            CompanyCreatedEvent::class,
            static function (CompanyCreatedEvent $event) use (&$profiles): void {
                $profiles[] = $event->businessProfile;
            },
        );

        $company = (self::getContainer()->get(CreateCompanyOwnerAccountAction::class))($this->newUser(), 'plain-password', 'Universal Event Co', false, BusinessProfile::UNIVERSAL);

        self::assertSame([BusinessProfile::UNIVERSAL], $profiles);
        self::assertSame('UNIVERSAL', $this->connection->fetchOne('SELECT business_profile FROM companies WHERE id = ?', [(string) $company->getId()]));
    }

    public function testRepeatedEventDoesNotDuplicateAnything(): void
    {
        $company = (self::getContainer()->get(CreateCompanyOwnerAccountAction::class))($this->newUser(), 'plain-password', 'Repeat Co', false);
        $companyId = (string) $company->getId();

        $this->em->clear();
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new CompanyCreatedEvent($companyId, $company->getBusinessProfile()));

        self::assertSame(self::FULL_SETUP, $this->onboardingOf($companyId));
    }

    public function testSubscriberFailureRollsBackCompany(): void
    {
        // Битый шаблон ОПиУ: подписчик Finance падает уже после того, как компания, счета и
        // статьи ДДС записаны в той же транзакции.
        self::getContainer()->set(DefaultPLCategoryTreeProvider::class, new DefaultPLCategoryTreeProvider(
            ['MARKETPLACE' => '/nonexistent/default_pl_tree.json'],
            self::getContainer()->get(PLCategoryTreeFileReader::class),
        ));

        try {
            (self::getContainer()->get(CreateCompanyOwnerAccountAction::class))($this->newUser(), 'plain-password', 'Rollback Co', false);
            self::fail('Создание компании должно упасть вместе с подписчиком.');
        } catch (\Throwable $e) {
            self::assertStringContainsString('default_pl_tree.json', $e->getMessage());
        }

        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM companies WHERE name = 'Rollback Co'"));
    }

    public function testBrokenCashflowCoreTemplateRollsBackCompany(): void
    {
        self::getContainer()->set(CashflowCoreTemplateReader::class, new CashflowCoreTemplateReader('/nonexistent/core.yaml'));

        try {
            (self::getContainer()->get(CreateCompanyOwnerAccountAction::class))($this->newUser(), 'plain-password', 'Cash Rollback Co', false);
            self::fail('Создание компании должно упасть вместе с шаблоном ядра ДДС.');
        } catch (CashflowCoreTemplateException $e) {
            self::assertStringContainsString('core.yaml', $e->getMessage());
        }

        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM companies WHERE name = 'Cash Rollback Co'"));
    }

    public function testBrokenPostingRulesTemplateRollsBackCompany(): void
    {
        self::getContainer()->set(CashPreset::class, new CashPreset('/nonexistent'));

        try {
            (self::getContainer()->get(CreateCompanyOwnerAccountAction::class))($this->newUser(), 'plain-password', 'Rules Rollback Co', false);
            self::fail('Создание компании должно упасть вместе с шаблоном правил.');
        } catch (ParseException $e) {
            self::assertStringContainsString('common.yaml', $e->getMessage());
        }

        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM companies WHERE name = 'Rules Rollback Co'"));
    }

    private function newUser(): User
    {
        return UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail(Uuid::uuid7()->toString().'@example.test')->build();
    }

    /**
     * @return array<string, int|string>
     */
    private function onboardingOf(string $companyId): array
    {
        $list = fn (string $sql): string => implode(', ', $this->connection->fetchFirstColumn($sql, [$companyId]));

        return [
            'money_accounts' => $list("SELECT type || ':' || name || ':' || currency FROM money_account WHERE company_id = ? ORDER BY type"),
            'project' => $list("SELECT system_code || ':' || name FROM project_directions WHERE company_id = ?"),
            'responsibility_center' => $list("SELECT code || ':' || name FROM financial_responsibility_centers WHERE company_id = ?"),
            'cashflow_system_categories' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cashflow_categories WHERE company_id = ? AND system_code IS NOT NULL', [$companyId]),
            'cashflow_core' => (string) $this->connection->fetchOne(
                "SELECT COUNT(*) FILTER (WHERE EXISTS (SELECT 1 FROM cashflow_categories ch WHERE ch.parent_id = c.id))
                    || ':' || COUNT(*) FILTER (WHERE NOT EXISTS (SELECT 1 FROM cashflow_categories ch WHERE ch.parent_id = c.id))
                    || ':' || COUNT(*) FILTER (WHERE NOT EXISTS (SELECT 1 FROM cashflow_categories ch WHERE ch.parent_id = c.id) AND c.description LIKE '%ОПиУ — %')
                    || ':' || COUNT(*) FILTER (WHERE NOT EXISTS (SELECT 1 FROM cashflow_categories ch WHERE ch.parent_id = c.id) AND c.operation_type IN ('INFLOW', 'OUTFLOW'))
                    || ':' || COUNT(*) FILTER (WHERE c.pl_category_id IS NOT NULL OR c.allow_pl_document)
                    || ':' || COUNT(*) FILTER (WHERE c.group_code IS NOT NULL)
                 FROM cashflow_categories c WHERE c.company_id = ? AND c.is_system = false",
                [$companyId],
            ),
            'pl_categories' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM pl_categories WHERE company_id = ?', [$companyId]),
            'balance_articles' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM balance_articles WHERE company_id = ?', [$companyId]),
            'balance_accounts' => $list('SELECT code FROM balance_accounts WHERE company_id = ? ORDER BY code'),
            'balance_rules' => (string) $this->connection->fetchOne(
                "SELECT COUNT(*) FILTER (WHERE rule NOT LIKE 'accrual:%') || ':' || COUNT(*) FILTER (WHERE rule LIKE 'accrual:%') || ':' || COALESCE(b.cash_settings->>'owner', 'off')
                 FROM balance_books b CROSS JOIN LATERAL jsonb_object_keys(b.cash_settings->'rules') rule WHERE b.company_id = ? GROUP BY b.cash_settings",
                [$companyId],
            ),
            // Пробный период: тариф, признак, длина в днях.
            'billing' => $list("SELECT t.code || ':' || s.is_trial || ':' || (s.paid_until - s.paid_from + 1) FROM billing_company_subscriptions s JOIN billing_tariffs t ON t.id = s.tariff_id WHERE s.company_id = ?"),
        ];
    }
}
