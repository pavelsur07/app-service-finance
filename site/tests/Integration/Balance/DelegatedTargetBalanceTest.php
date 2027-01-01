<?php

declare(strict_types=1);

namespace App\Tests\Integration\Balance;

use App\Balance\Application\BalanceLedgerService;
use App\Balance\Application\BalancePeriodAction;
use App\Balance\Application\CashReconciliation;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Company\Facade\CompanyFacade;
use App\Shared\Service\ActiveCompanyService;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20260914120000;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

require_once dirname(__DIR__, 3).'/migrations/Version20260914120000.php';

/** Установка остатка счёта из фонового источника: права автора без HTTP-сессии. */
final class DelegatedTargetBalanceTest extends IntegrationTestCase
{
    private BalanceLedgerService $sessionLedger;
    private BalanceAccess $access;
    private BalanceLedgerService $backgroundLedger;
    private string $companyId;
    private string $actorId;
    /** @var array<string, string> */
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $schema = 'ledger_delegated_'.str_replace('-', '', Uuid::uuid7()->toString());
        $this->connection->executeStatement('CREATE SCHEMA '.$schema);
        $this->connection->executeStatement('SET LOCAL search_path TO '.$schema.', public');
        $migration = new Version20260914120000($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail(Uuid::uuid7()->toString().'@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($user)->build();
        $this->em->persist($user);
        $this->em->persist($company);
        $this->em->flush();
        $this->companyId = (string) $company->getId();
        $this->actorId = (string) $user->getId();
        $companies = self::getContainer()->get(CompanyFacade::class);

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $activeCompany = $this->createMock(ActiveCompanyService::class);
        $activeCompany->method('getActiveCompany')->willReturn($company);
        $this->access = new BalanceAccess($security, $companies, $this->connection, $activeCompany);
        $this->sessionLedger = new BalanceLedgerService($this->connection, $this->access);

        // Фон: ни пользователя в сессии, ни активной компании.
        $noUser = $this->createMock(Security::class);
        $noUser->method('getUser')->willReturn(null);
        $noCompany = $this->createMock(ActiveCompanyService::class);
        $noCompany->method('getActiveCompany')->willThrowException(new \LogicException('No active company in background.'));
        $this->backgroundLedger = new BalanceLedgerService($this->connection, new BalanceAccess($noUser, $companies, $this->connection, $noCompany));

        $this->sessionLedger->configureBook($this->companyId, 'RUB', '2025-01-01', $this->actorId);
        foreach (['money' => 'asset', 'stock' => 'asset', 'equity' => 'passive'] as $name => $type) {
            $articleId = Uuid::uuid7()->toString();
            $accountId = Uuid::uuid7()->toString();
            $this->connection->insert('balance_articles', ['id' => $articleId, 'company_id' => $this->companyId, 'name' => $name, 'type' => $type, 'kind' => 'article', 'level' => 1, 'created_at' => '2025-01-01', 'updated_at' => '2025-01-01']);
            $this->connection->insert('balance_accounts', ['id' => $accountId, 'company_id' => $this->companyId, 'article_id' => $articleId, 'code' => $name, 'name' => $name, 'created_at' => '2025-01-01', 'updated_at' => '2025-01-01']);
            $this->accounts[$name] = $accountId;
        }
    }

    public function testSetsTargetWithPassiveCounterAndReplayReturnsSameDocument(): void
    {
        $this->opening();
        $id = $this->post('stock', 'equity', '2025-01-05', '3000000', 'k1');

        self::assertNotNull($id);
        self::assertSame('3000000', $this->balance('stock'));
        self::assertSame('13000000', $this->balance('equity'));
        $operations = $this->operations();
        self::assertSame($id, $this->post('stock', 'equity', '2025-01-05', '3000000', 'k1'));
        self::assertSame($operations, $this->operations());
        self::assertSame(['posted', 'correction'], array_values($this->connection->fetchAssociative('SELECT status, kind FROM balance_operations WHERE id = ?', [$id]) ?: []));
    }

    public function testDecreaseWithAssetCounterMovesValueBetweenAssets(): void
    {
        $this->opening();
        $this->post('stock', 'equity', '2025-01-05', '3000000', 'k1');
        $this->post('stock', 'money', '2025-01-06', '1000000', 'k2');

        self::assertSame('1000000', $this->balance('stock'));
        self::assertSame('12000000', $this->balance('money'));
        self::assertSame('13000000', $this->balance('equity'));
    }

    public function testUnchangedTargetCreatesNothing(): void
    {
        $this->opening();
        $this->post('stock', 'equity', '2025-01-05', '3000000', 'k1');
        $operations = $this->operations();

        self::assertNull($this->post('stock', 'equity', '2025-01-06', '3000000', 'k2'));
        self::assertSame($operations, $this->operations());
    }

    public function testActorWithoutFinancialRightsIsRejectedWithoutDocument(): void
    {
        $this->opening();
        $stranger = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail(Uuid::uuid7()->toString().'@example.test')->build();
        $this->em->persist($stranger);
        $this->em->flush();
        $operations = $this->operations();

        try {
            $this->backgroundLedger->postDelegatedTargetBalance($this->companyId, (string) $stranger->getId(), $this->accounts['stock'], $this->accounts['equity'], '2025-01-05', '3000000', 'RUB', 'Остатки складов', 'k-stranger');
            self::fail('Actor without rights must not post.');
        } catch (AccessDeniedException) {
        }
        self::assertSame($operations, $this->operations());
    }

    public function testUninitializedBookIsADomainError(): void
    {
        $this->expectException(BalanceLedgerException::class);
        $this->post('stock', 'equity', '2025-01-05', '3000000', 'k1');
    }

    public function testSameAccountAsCounterIsRejected(): void
    {
        $this->opening();
        $this->expectException(BalanceLedgerException::class);
        $this->post('stock', 'stock', '2025-01-05', '3000000', 'k1');
    }

    public function testSourceCurrencyMustMatchBook(): void
    {
        $this->opening();
        $operations = $this->operations();
        try {
            $this->backgroundLedger->postDelegatedTargetBalance($this->companyId, $this->actorId, $this->accounts['stock'], $this->accounts['equity'], '2025-01-05', '3000000', 'USD', 'Остатки складов', 'k-usd');
            self::fail('Currency mismatch must be rejected.');
        } catch (BalanceLedgerException) {
        }
        self::assertSame($operations, $this->operations());
    }

    public function testForeignDraftUnderSameKeyIsNotPosted(): void
    {
        $this->opening();
        $this->sessionLedger->saveDraft($this->companyId, $this->actorId, 'k-draft', 'operation', '2025-01-05', 'Ручной черновик', [
            ['accountId' => $this->accounts['money'], 'direction' => 'decrease', 'amount' => '10'],
            ['accountId' => $this->accounts['stock'], 'direction' => 'increase', 'amount' => '10'],
        ]);
        try {
            $this->post('stock', 'equity', '2025-01-05', '3000000', 'k-draft');
            self::fail('Draft under the same key must not be posted by the integration.');
        } catch (BalanceLedgerException) {
        }
        self::assertSame('draft', $this->connection->fetchOne('SELECT status FROM balance_operations WHERE company_id = ? AND request_key = ?', [$this->companyId, 'k-draft']));
    }

    public function testUnchangedTargetInClosedPeriodIsReportedNotHidden(): void
    {
        $this->opening();
        $this->post('stock', 'equity', '2025-01-05', '3000000', 'k1');
        $this->connection->insert('balance_periods', ['id' => Uuid::uuid7()->toString(), 'company_id' => $this->companyId, 'month' => '2025-01-01', 'is_closed' => 'true',
            'changed_by' => $this->actorId, 'reason' => 'Закрыт', 'changed_at' => '2025-02-01 00:00:00']);

        $this->expectException(BalanceLedgerException::class);
        $this->post('stock', 'equity', '2025-01-06', '3000000', 'k2');
    }

    public function testPassiveTargetIsRejected(): void
    {
        $this->opening();
        $this->expectException(BalanceLedgerException::class);
        $this->post('equity', 'money', '2025-01-05', '3000000', 'k-passive');
    }

    public function testSessionPathsStillRequireSession(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->backgroundLedger->saveDraft($this->companyId, $this->actorId, 'draft', 'opening', '2025-01-01', 'Основание', []);
    }

    public function testSameDayReplacementIsOneCheckpointForBackdatingRebuildAndClosing(): void
    {
        $this->opening();
        $receipt = $this->cash(null, 'first', '100');
        $this->post('stock', 'money', '2025-01-05', '10010000', 'spent');
        $this->cash($receipt, 'amend', '101');
        $this->cash(null, 'backdate', '1', '2025-01-04');
        $this->sessionLedger->rebuildCurrentStates($this->companyId, $this->actorId, 'Сверка');
        self::assertSame('200', $this->balance('money'));
        $this->connection->executeStatement('ALTER TABLE balance_books ADD COLUMN IF NOT EXISTS cash_settings JSONB');
        $period = new BalancePeriodAction($this->connection, $this->access, new \App\Balance\Application\PeriodChecks($this->connection, new LedgerQuery($this->connection), self::getContainer()->get(CashReconciliation::class), self::getContainer()->get(\App\Balance\Application\AccrualReconciliation::class)));
        self::assertSame(['drafts' => 0], $period($this->companyId, $this->actorId, '2025-01-01', true, 'Проверка'));
    }

    public function testCorrectSpentReceiptWithoutTransientOverdraft(): void
    {
        $this->opening();
        $receipt = $this->cash(null, 'first', '100');
        $this->post('stock', 'money', '2025-01-06', '10010000', 'spent');
        self::assertSame('0', $this->balance('money'));
        $this->cash($receipt, 'amend', '101');
        self::assertSame('100', $this->balance('money'));
        $this->sessionLedger->rebuildCurrentStates($this->companyId, $this->actorId, 'Сверка');
        self::assertSame('100', $this->balance('money'));
    }

    public function testCorrectionCannotHideLaterOverdraftOrMoveReceiptPastPayment(): void
    {
        $this->opening();
        $receipt = $this->cash(null, 'first', '100');
        $this->post('stock', 'money', '2025-01-06', '10010000', 'spent');
        $this->cash(null, 'late', '100', '2025-01-10');
        foreach ([['99', '2025-01-05'], ['101', '2025-01-07']] as [$amount, $date]) {
            try {
                $this->cash($receipt, 'amend', $amount, $date);
                self::fail('Intermediate overdraft is forbidden.');
            } catch (BalanceLedgerException $error) {
                self::assertStringContainsString('отрицательный остаток', $error->getMessage());
            }
            self::assertSame(4, $this->operations());
            self::assertSame('10000', $this->balance('money'));
        }
    }

    public function testCashReplacementAndDeletionAreIdempotentAndUseOriginalReversalDate(): void
    {
        $this->opening();
        $first = $this->cash(null, 'first', '10');
        self::assertNotNull($first);
        self::assertSame($first, $this->cash(null, 'first', '10'));
        $second = $this->cash($first, 'second', '15', '2025-01-08');
        self::assertNotNull($second);
        self::assertSame($second, $this->cash($first, 'second', '15', '2025-01-08'));
        self::assertSame(4, $this->operations());
        self::assertSame('10001500', $this->balance('money'));
        self::assertSame('2025-01-05', $this->connection->fetchOne('SELECT operation_date FROM balance_operations WHERE company_id = ? AND original_operation_id = ?', [$this->companyId, $first]));
        self::assertNull($this->cash($second, 'delete', null));
        self::assertNull($this->cash($second, 'delete', null));
        self::assertSame(5, $this->operations());
        self::assertSame('10000000', $this->balance('money'));
    }

    public function testCashReplacementCannotLeaveOrphanReversalWhenNewPeriodIsClosed(): void
    {
        $this->opening();
        $first = $this->cash(null, 'first', '10');
        $this->connection->insert('balance_periods', ['id' => Uuid::uuid7()->toString(), 'company_id' => $this->companyId, 'month' => '2025-02-01', 'is_closed' => 'true',
            'changed_by' => $this->actorId, 'reason' => 'Закрыт', 'changed_at' => '2025-03-01 00:00:00']);
        try {
            $this->cash($first, 'second', '15', '2025-02-01');
            self::fail('Replacement must fail in a closed period.');
        } catch (BalanceLedgerException $error) {
            self::assertStringContainsString('Период закрыт', $error->getMessage());
        }
        self::assertSame(2, $this->operations());
        self::assertSame('10001000', $this->balance('money'));
    }

    public function testManualReversalOfCashPostingIsForbidden(): void
    {
        $this->opening();
        $first = $this->cash(null, 'first', '10');
        self::assertNotNull($first);
        $this->expectException(BalanceLedgerException::class);
        $this->sessionLedger->reverse($this->companyId, $this->actorId, $first, '2025-01-06', 'Сторно', 'manual');
    }

    public function testManualDraftCannotReserveCashKey(): void
    {
        $this->opening();
        $this->expectException(BalanceLedgerException::class);
        $this->sessionLedger->saveDraft($this->companyId, $this->actorId, 'cash:first:post', 'operation', '2025-01-05', 'Ручной документ', []);
    }

    public function testSameCashKeyCannotChangeAmount(): void
    {
        $this->opening();
        $this->cash(null, 'first', '10');
        $this->expectException(BalanceLedgerException::class);
        $this->cash(null, 'first', '15');
    }

    public function testCashRequiresCurrentOwnerEvenForDeletion(): void
    {
        $this->opening();
        $first = $this->cash(null, 'first', '10');
        $newOwner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail(Uuid::uuid7()->toString().'@example.test')->build();
        $this->em->persist($newOwner);
        $this->em->flush();
        $this->connection->update('companies', ['user_id' => $newOwner->getId()], ['id' => $this->companyId]);
        $this->expectException(AccessDeniedException::class);
        $this->connection->transactional(fn () => $this->backgroundLedger->replaceCashPosting($this->companyId, $this->actorId, $first, '2025-01-05', 'Отмена', 'delete', []));
    }

    private function cash(?string $previous, string $key, ?string $amount, string $date = '2025-01-05'): ?string
    {
        return $this->connection->transactional(fn () => $this->backgroundLedger->replaceCashPosting($this->companyId, $this->actorId, $previous, $date, 'ДДС', $key, null === $amount ? [] : [
            ['accountId' => $this->accounts['money'], 'direction' => 'increase', 'amount' => $amount],
            ['accountId' => $this->accounts['equity'], 'direction' => 'increase', 'amount' => $amount],
        ]));
    }

    private function post(string $account, string $counter, string $date, string $targetMinor, string $key): ?string
    {
        return $this->backgroundLedger->postDelegatedTargetBalance($this->companyId, $this->actorId, $this->accounts[$account], $this->accounts[$counter], $date, $targetMinor, 'RUB', 'Остатки складов', $key);
    }

    private function opening(): void
    {
        $id = $this->sessionLedger->saveDraft($this->companyId, $this->actorId, Uuid::uuid7()->toString(), 'opening', '2025-01-01', 'Основание', [
            ['accountId' => $this->accounts['money'], 'direction' => 'increase', 'amount' => '100000'],
            ['accountId' => $this->accounts['equity'], 'direction' => 'increase', 'amount' => '100000'],
        ]);
        $this->sessionLedger->post($this->companyId, $this->actorId, $id, 1, true);
    }

    private function operations(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id = ?', [$this->companyId]);
    }

    private function balance(string $account): string
    {
        return (string) $this->connection->fetchOne('SELECT balance FROM balance_account_states WHERE company_id = ? AND account_id = ?', [$this->companyId, $this->accounts[$account]]);
    }
}
