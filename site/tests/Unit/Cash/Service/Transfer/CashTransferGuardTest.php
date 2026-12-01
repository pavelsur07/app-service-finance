<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Service\Transfer;

use App\Cash\Application\Service\Transfer\CashTransferGuard;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Exception\FinancePeriodLockedException;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class CashTransferGuardTest extends TestCase
{
    private CashTransferGuard $guard;
    private Company $company;

    protected function setUp(): void
    {
        $this->guard = new CashTransferGuard();
        $this->company = new Company(Uuid::uuid4()->toString(), new User(Uuid::uuid4()->toString()));
    }

    public function testAcceptsTwoActiveFiatAccountsOpenedBeforeDate(): void
    {
        $this->guard->assertAccounts($this->account(), $this->account(), new \DateTimeImmutable('2026-08-09'));

        $this->addToAssertionCount(1);
    }

    public function testRejectsSameAccount(): void
    {
        $account = $this->account();

        $this->expectExceptionObject(new \DomainException('Счета перевода должны различаться.'));

        $this->guard->assertAccounts($account, $account, new \DateTimeImmutable('2026-08-09'));
    }

    public function testRejectsInactiveAccount(): void
    {
        $inactive = $this->account()->setIsActive(false);

        $this->expectExceptionObject(new \DomainException('Переводы разрешены только между активными счетами.'));

        $this->guard->assertAccounts($this->account(), $inactive, new \DateTimeImmutable('2026-08-09'));
    }

    public function testRejectsCryptoWallet(): void
    {
        $this->expectExceptionObject(new \DomainException('Криптовалютные счета не поддерживаются переводами ДДС.'));

        $this->guard->assertAccounts(
            $this->account(MoneyAccountType::CRYPTO_WALLET),
            $this->account(),
            new \DateTimeImmutable('2026-08-09'),
        );
    }

    public function testRejectsDateBeforeAccountOpening(): void
    {
        $this->expectExceptionObject(new \DomainException('Дата перевода не может быть раньше даты открытия счёта.'));

        $this->guard->assertAccounts($this->account(), $this->account(), new \DateTimeImmutable('2025-12-31'));
    }

    public function testPeriodWithoutLockIsOpen(): void
    {
        $this->guard->assertPeriodIsOpen($this->company, new \DateTimeImmutable('2020-01-01'));

        $this->addToAssertionCount(1);
    }

    public function testDateOnLockBoundaryIsOpen(): void
    {
        $this->company->setFinanceLockBefore(new \DateTimeImmutable('2026-08-10'));

        $this->guard->assertPeriodIsOpen($this->company, new \DateTimeImmutable('2026-08-10 15:00'));

        $this->addToAssertionCount(1);
    }

    public function testDateBeforeLockIsRejected(): void
    {
        $this->company->setFinanceLockBefore(new \DateTimeImmutable('2026-08-10'));

        $this->expectException(FinancePeriodLockedException::class);
        $this->expectExceptionMessage('Период закрыт. Операции с датами ранее 10.08.2026 запрещены.');

        $this->guard->assertPeriodIsOpen($this->company, new \DateTimeImmutable('2026-08-09 23:59'));
    }

    private function account(MoneyAccountType $type = MoneyAccountType::BANK): MoneyAccount
    {
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $this->company, $type, 'Account '.Uuid::uuid4(), 'RUB');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));

        return $account;
    }
}
