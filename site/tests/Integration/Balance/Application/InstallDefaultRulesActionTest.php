<?php

declare(strict_types=1);

namespace App\Tests\Integration\Balance\Application;

use App\Balance\Application\BalanceLedgerService;
use App\Balance\Application\CashPostingSettings;
use App\Balance\Application\CashPresetCatalog;
use App\Company\Application\CreateCompanyOwnerAccountAction;
use App\Company\Entity\Company;
use App\Company\Enum\BusinessProfile;
use App\Company\Event\CompanyCreatedEvent;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** Новый кабинет получает правила своего профиля сразу, автопроведение остаётся выключенным. */
final class InstallDefaultRulesActionTest extends IntegrationTestCase
{
    /** @param array<string, string> $own */
    #[DataProvider('profiles')]
    public function testNewCompanyGetsRulesOfItsProfileWithPostingOff(BusinessProfile $profile, array $own): void
    {
        $company = $this->company($profile);
        $id = (string) $company->getId();
        $settings = $this->settings()->read($id);

        self::assertNull($settings['owner']);
        self::assertNull($settings['accrualFrom'] ?? null);
        self::assertSame(1, $settings['revision']);
        self::assertArrayNotHasKey('undo', $settings);
        self::assertEqualsCanonicalizing(array_keys($settings['rules']), $settings['presetKeys'] ?? null);
        $rules = $this->named($id);
        foreach ($own + [
            'money:Основной счет' => 'ACC_MAIN_BANK',
            'money:Основная' => 'ACC_MAIN_REGISTER',
            'out:OP_OUT_SALARY' => 'ACC_PAYROLL',
            'accrual:OVERHEAD_ADMIN_PAYROLL' => 'ACC_PAYROLL',
            'out:OP_OUT_RENT' => 'ACC_SERVICES',
            'accrual:OVERHEAD_PROD_RENT' => 'ACC_SERVICES',
        ] as $key => $code) {
            self::assertSame($code, $rules[$key] ?? '', $key);
        }
        self::assertSame([null], $this->connection->fetchFirstColumn("SELECT author_id FROM balance_audit_events WHERE company_id=? AND action='cash_settings'", [$id]));
    }

    /** @return iterable<string, array{BusinessProfile, array<string, string>}> */
    public static function profiles(): iterable
    {
        yield 'маркетплейсы: выплату площадки разбирают по контрагенту' => [BusinessProfile::MARKETPLACE, ['in:OP_IN_CUSTOMERS' => '', 'accrual:source:marketplace_wb' => 'ACC_AR_WB', 'accrual:source:marketplace_ozon' => 'ACC_AR_OZON']];
        yield 'базовый' => [BusinessProfile::UNIVERSAL, ['in:OP_IN_CUSTOMERS' => 'ACC_ADVANCES_RECEIVED', 'accrual:REV_SALES' => 'ACC_ADVANCES_RECEIVED', 'accrual:source:marketplace_wb' => '']];
    }

    public function testOwnerOnlyTurnsPostingOn(): void
    {
        $company = $this->company(BusinessProfile::MARKETPLACE);
        $id = (string) $company->getId();
        $actor = (string) $company->getUser()?->getId();
        $rules = $this->settings()->read($id)['rules'];
        self::getContainer()->get(BalanceLedgerService::class)->configureBook($id, 'RUB', '2026-10-01', $actor);
        $this->connection->update('balance_books', ['initialized' => 1], ['company_id' => $id]);

        // Те же правила предложило бы окно шаблона: после установки добавить нечего.
        $catalog = self::getContainer()->get(CashPresetCatalog::class);
        self::assertSame([[], []], [$catalog->build($id)['suggestions'], $catalog->accruals($id)['suggestions']]);
        $denied = $this->connection->fetchFirstColumn('SELECT code FROM balance_accounts WHERE company_id=? AND NOT allow_negative', [$id]);
        self::assertSame([], array_intersect($catalog->settlementCodes($id), $denied), 'Счета расчётов нового кабинета обязаны переживать минус.');

        self::assertSame(2, $this->settings()->save($id, $actor, 1, [], true));
        $settings = $this->settings()->read($id);
        self::assertSame([$actor, $rules], [$settings['owner'], $settings['rules']]);
    }

    public function testRepeatedEventKeepsChangedRules(): void
    {
        $company = $this->company(BusinessProfile::UNIVERSAL);
        $id = (string) $company->getId();
        $actor = (string) $company->getUser()?->getId();
        self::getContainer()->get(BalanceLedgerService::class)->configureBook($id, 'RUB', '2026-10-01', $actor);
        $this->settings()->save($id, $actor, 1, array_fill_keys(array_keys($this->settings()->read($id)['rules']), ''));

        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new CompanyCreatedEvent($id, BusinessProfile::UNIVERSAL));

        self::assertSame([[], 2], [$this->settings()->read($id)['rules'], $this->settings()->read($id)['revision']]);
    }

    public function testBookInAnotherCurrencyReleasesMoneyAccounts(): void
    {
        $company = $this->company(BusinessProfile::UNIVERSAL);
        $id = (string) $company->getId();
        $before = $this->settings()->read($id)['rules'];
        self::getContainer()->get(BalanceLedgerService::class)->configureBook($id, 'USD', '2026-10-01', (string) $company->getUser()?->getId());

        $settings = $this->settings()->read($id);
        self::assertSame(array_filter($before, static fn (string $key): bool => !str_starts_with($key, 'money:'), \ARRAY_FILTER_USE_KEY), $settings['rules']);
        self::assertSame(2, $settings['revision']);
    }

    private function company(BusinessProfile $profile): Company
    {
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail(Uuid::uuid7()->toString().'@example.test')->build();

        $company = (self::getContainer()->get(CreateCompanyOwnerAccountAction::class))($user, 'plain-password', 'Rules Co', false, $profile);

        // Владелец открыл свой кабинет.
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->getSession()->set('active_company_id', $company->getId());
        self::getContainer()->get(RequestStack::class)->push($request);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        return $company;
    }

    private function settings(): CashPostingSettings
    {
        return self::getContainer()->get(CashPostingSettings::class);
    }

    /** @return array<string, string> правило с кодом статьи вместо id => код счёта */
    private function named(string $companyId): array
    {
        $names = $this->connection->fetchAllKeyValue("SELECT id::text, name FROM money_account WHERE company_id=:id UNION ALL SELECT id::text, COALESCE(NULLIF(group_code,''),name) FROM cashflow_categories WHERE company_id=:id UNION ALL SELECT id::text, code FROM pl_categories WHERE company_id=:id", ['id' => $companyId]);
        $codes = $this->connection->fetchAllKeyValue('SELECT id, code FROM balance_accounts WHERE company_id=?', [$companyId]);
        $result = [];
        foreach ($this->settings()->read($companyId)['rules'] as $key => $account) {
            $parts = explode(':', $key);
            $last = array_pop($parts);
            $parts = array_diff($parts, ['category']);
            $result[implode(':', [...$parts, $names[$last] ?? $last])] = $codes[$account];
        }

        return $result;
    }
}
