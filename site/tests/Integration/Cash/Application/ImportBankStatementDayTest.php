<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Cash\Application\DTO\BankStatementDayInput;
use App\Cash\Application\DTO\BankStatementDayResult;
use App\Cash\Application\DTO\BankStatementLineInput;
use App\Cash\Application\DTO\StatementImportSummary;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Import\ImportLog;
use App\Cash\Exception\StatementImportOutsideTransactionException;
use App\Cash\Exception\StatementImportTargetNotFoundException;
use App\Cash\Facade\CashFacade;
use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

/**
 * Импорт дня банковской выписки через CashFacade — контракт для BankSync. Вызов — внутри
 * `wrapInTransaction()`, как из handler'а: внешнюю транзакцию DAMA DBAL не видит.
 */
final class ImportBankStatementDayTest extends IntegrationTestCase
{
    private const SOURCE = 'alfa';

    private Company $company;
    private MoneyAccount $account;
    private CashFacade $facade;

    public function testOneCImportsConfirmedMovementsOnlyAndDeduplicatesAcrossSnapshots(): void
    {
        $id = Uuid::uuid7()->toString();
        $actor = (string) $this->company->getUser()?->getId();
        $token = self::getContainer()->get(\App\OneC\Application\CreateConnectionAction::class)($id, $this->companyId(), $actor, 'БП');
        $handshake = (string) file_get_contents(__DIR__.'/../../../../src/OneC/Contract/v1/examples/handshake_request.json');
        self::getContainer()->get(\App\OneC\Application\HandshakeAction::class)($token, $handshake);
        $body = json_decode($handshake, true, flags: \JSON_THROW_ON_ERROR);
        $org = $body['organizations'][0]['guid'];
        $bank = $body['organizations'][0]['bank_accounts'][0]['guid'];
        self::getContainer()->get(\App\OneC\Application\SetOrganizationExportAction::class)($id, $this->companyId(), $org, true, $actor);
        self::getContainer()->get(\App\OneC\Application\SetBankAccountLinkAction::class)($id, $this->companyId(), $bank, $this->accountId(), $actor);
        $receive = self::getContainer()->get(\App\OneC\Application\ReceivePackageAction::class);
        $handler = self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class);
        $date = date('Y-m-d');
        $doc = ['guid' => Uuid::uuid7()->toString(), 'organization_guid' => $org, 'bank_account_guid' => $bank,
            'direction' => 'inflow', 'posted' => true, 'deletion_mark' => false, 'date' => $date, 'amount' => '105.50',
            'counterparty' => ['name' => 'ООО Тест', 'inn' => '7701234567']];
        foreach ([false, true, true] as $i => $confirmed) {
            $package = Uuid::uuid7()->toString();
            $json = json_encode([
                'package_id' => $package, 'base_id' => $body['base_id'], 'processor_version' => '1.0',
                'organization_guids' => [$org], 'kind' => 'bank_statements', 'period_from' => $date, 'period_to' => $date,
                'part' => 1, 'parts_total' => 2, 'snapshot_at' => date(\DATE_ATOM),
                'balances' => [['bank_account_guid' => $bank, 'opening' => '0.00', 'closing' => '105.50']],
                'documents' => [$doc + ['bank_confirmed' => $confirmed]],
            ], \JSON_THROW_ON_ERROR);
            $receive($token, static fn (): string => $json);
            $second = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            $second['part'] = 2;
            $second['documents'] = [
                array_replace($doc, ['guid' => Uuid::uuid7()->toString(), 'posted' => false]),
                array_replace($doc, ['guid' => Uuid::uuid7()->toString(), 'deletion_mark' => true]),
                array_replace($doc, ['guid' => Uuid::uuid7()->toString(), 'purpose' => str_repeat('а', 1025)]),
                array_replace($doc, ['guid' => Uuid::uuid7()->toString(), 'purpose' => "a\0b"]),
                array_replace($doc, ['guid' => Uuid::uuid7()->toString(), 'counterparty' => ['name' => str_repeat('а', 256), 'inn' => '7701234567']]),
            ];
            $receive($token, static fn (): string => json_encode($second, \JSON_THROW_ON_ERROR));
            $message = new \App\OneC\Message\ImportPackage($this->companyId(), $id, $package);
            $handler($message);
            $handler($message);
            self::assertSame(0 === $i ? 0 : 1, $this->countTransactions());
            $result = json_decode($this->em->getConnection()->fetchOne('SELECT import_result FROM onec_package WHERE package_id = ? AND part = 1', [$package]), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(3, $result['errors']);
            self::assertSame($confirmed ? 2 : 3, $result['skipped']);
            if ($confirmed) {
                self::assertSame('0.00', $result['reconciliation'][$bank]['closing_delta']);
            }
            self::assertSame(1 === $i ? 1 : 0, $result['created']);
            self::assertSame(2 === $i ? 1 : 0, $result['duplicates']);
            $repo = self::getContainer()->get(\App\OneC\Infrastructure\Repository\OneCConnectionRepository::class);
            $connection = $repo->getForCompany($id, $this->companyId());
            self::assertCount(1, $repo->bankAccounts($connection));
            self::assertSame([], $repo->packages($connection, 'invoices'));
            $entry = array_column($repo->packages($connection), null, 'packageId')[$package];
            self::assertSame($result, $entry->result);
            self::assertSame('105.50', $entry->balances[$bank]['closing']);
        }
        self::assertNotEmpty($this->em->getConnection()->fetchOne("SELECT counterparty_id FROM cash_transaction WHERE company_id = ? AND import_source = 'onec'", [$this->companyId()]));
    }

    public function testOneCSkipsOperationsBeforeTheStartDateOfTheLink(): void
    {
        $id = Uuid::uuid7()->toString();
        $actor = (string) $this->company->getUser()?->getId();
        $token = self::getContainer()->get(\App\OneC\Application\CreateConnectionAction::class)($id, $this->companyId(), $actor, 'БП');
        $handshake = (string) file_get_contents(__DIR__.'/../../../../src/OneC/Contract/v1/examples/handshake_request.json');
        self::getContainer()->get(\App\OneC\Application\HandshakeAction::class)($token, $handshake);
        $body = json_decode($handshake, true, flags: \JSON_THROW_ON_ERROR);
        $org = $body['organizations'][0]['guid'];
        $bank = $body['organizations'][0]['bank_accounts'][0]['guid'];
        self::getContainer()->get(\App\OneC\Application\SetOrganizationExportAction::class)($id, $this->companyId(), $org, true, $actor);
        $link = self::getContainer()->get(\App\OneC\Application\SetBankAccountLinkAction::class);
        [$before, $start, $after] = [new \DateTimeImmutable('-3 days'), new \DateTimeImmutable('-2 days'), new \DateTimeImmutable('-1 day')];
        // История из файла: та же операция, что придёт из 1С.
        $this->importDay($this->accountId(), 'file', new BankStatementDayInput($before, [new BankStatementLineInput('file-1', true, '100.00', 'RUB', $before, null)]));
        $link($id, $this->companyId(), $bank, $this->accountId(), $actor, $start);
        $documents = array_map(static fn (\DateTimeImmutable $date): array => [
            'guid' => Uuid::uuid7()->toString(), 'organization_guid' => $org, 'bank_account_guid' => $bank, 'direction' => 'inflow',
            'posted' => true, 'deletion_mark' => false, 'bank_confirmed' => true, 'date' => $date->format('Y-m-d'), 'amount' => '100.00',
        ], [$before, $start, $after]);
        $import = function () use ($id, $token, $body, $org, $bank, $before, $after, $documents): array {
            $package = Uuid::uuid7()->toString();
            $json = json_encode([
                'package_id' => $package, 'base_id' => $body['base_id'], 'processor_version' => '1.0', 'organization_guids' => [$org],
                'kind' => 'bank_statements', 'period_from' => $before->format('Y-m-d'), 'period_to' => $after->format('Y-m-d'),
                'part' => 1, 'parts_total' => 1, 'snapshot_at' => date(\DATE_ATOM),
                'balances' => [['bank_account_guid' => $bank, 'opening' => '0.00', 'closing' => '300.00']], 'documents' => $documents,
            ], \JSON_THROW_ON_ERROR);
            self::getContainer()->get(\App\OneC\Application\ReceivePackageAction::class)($token, static fn (): string => $json);
            self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class)(new \App\OneC\Message\ImportPackage($this->companyId(), $id, $package));
            $result = json_decode($this->em->getConnection()->fetchOne('SELECT import_result FROM onec_package WHERE package_id = ? AND part = 1', [$package]), true, flags: \JSON_THROW_ON_ERROR);

            return [$result['created'], $result['duplicates'], $result['skipped'], $result['before_start'], $result['errors'], $result['reconciliation'][$bank]['closing_delta']];
        };

        self::assertSame([2, 0, 1, 1, 0, '0.00'], $import(), 'Операция до даты начала не задвоила историю из файла.');
        self::assertSame(3, $this->countTransactions());
        self::assertSame([0, 2, 1, 1, 0, '0.00'], $import());

        $link($id, $this->companyId(), $bank, $this->accountId(), $actor, $after);
        self::assertSame([0, 2, 1, 1, 0, '0.00'], $import(), 'Уже загруженная операция остаётся повтором и после сдвига даты вперёд.');
    }

    protected function setUp(): void
    {
        parent::setUp();

        [$this->company, $this->account] = $this->createCompanyWithAccount('40702810900000000001');
        $this->em->flush();
        $this->facade = self::getContainer()->get(CashFacade::class);
    }

    public function testDayIsImportedWithSystemProjectAndRepeatedDayAddsNothing(): void
    {
        $day = $this->day([
            $this->line('uuid-1', true, '1500.50'),
            $this->line('uuid-2', false, '200.00', 'RUB'),
        ]);

        $first = $this->importDay($this->accountId(), self::SOURCE, $day);
        $second = $this->importDay($this->accountId(), self::SOURCE, $day);

        self::assertSame([2, 0, 0], [$first->created, $first->skippedDuplicates, $first->errors]);
        self::assertSame([0, 2, 0], [$second->created, $second->skippedDuplicates, $second->errors]);

        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT external_id, import_source, direction, amount, currency, project_direction_id, responsibility_center_id
             FROM cash_transaction WHERE company_id = :companyId ORDER BY external_id',
            ['companyId' => $this->companyId()],
        );
        self::assertCount(2, $rows);
        self::assertSame(['uuid-1', self::SOURCE, 'INFLOW', '1500.50', 'RUB'], array_slice(array_values($rows[0]), 0, 5));
        self::assertSame(['uuid-2', self::SOURCE, 'OUTFLOW', '200.00', 'RUB'], array_slice(array_values($rows[1]), 0, 5));
        self::assertNotNull($rows[0]['project_direction_id']);
        self::assertNotNull($rows[0]['responsibility_center_id']);
    }

    public function testClosedPeriodGetsNoNewOperationsAndKeepsImportedOnesAsDuplicates(): void
    {
        $lock = new \DateTimeImmutable('today')->modify('-1 day');
        $line = static fn (string $id, \DateTimeImmutable $date): BankStatementLineInput => new BankStatementLineInput($id, true, '10.00', 'RUB', $date, null);
        $closed = $lock->modify('-1 day');
        $this->importDay($this->accountId(), self::SOURCE, new BankStatementDayInput($closed, [$line('old', $closed)]));
        $this->em->getConnection()->executeStatement('UPDATE companies SET finance_lock_before = ? WHERE id = ?', [$lock->format('Y-m-d'), $this->companyId()]);

        $result = $this->importDay($this->accountId(), self::SOURCE, new BankStatementDayInput($closed, [$line('old', $closed), $line('late', $closed)]));
        self::assertSame([0, 1, 0, 1], [$result->created, $result->skippedDuplicates, $result->errors, $result->closedPeriod]);

        $open = $this->importDay($this->accountId(), self::SOURCE, new BankStatementDayInput($lock, [$line('first-open-day', $lock)]));
        self::assertSame([1, 0], [$open->created, $open->closedPeriod]);
        self::assertSame(2, $this->countTransactions());
    }

    public function testCreatedOperationsKeepTheImportThatCreatedThem(): void
    {
        $day = $this->day([$this->line('uuid-1', true, '1500.50'), $this->line('uuid-2', false, '200.00')]);
        $first = $this->facade->startStatementImportLog($this->companyId(), 'bank:alfa');
        $this->em->flush();
        $this->em->wrapInTransaction(fn () => $this->facade->importBankStatementDay($this->companyId(), $this->accountId(), self::SOURCE, $day, $first));
        $second = $this->facade->startStatementImportLog($this->companyId(), 'bank:alfa');
        $this->em->flush();
        $repeat = $this->em->wrapInTransaction(fn () => $this->facade->importBankStatementDay($this->companyId(), $this->accountId(), self::SOURCE, $day, $second));

        self::assertSame([0, 2, 0], [$repeat->created, $repeat->skippedDuplicates, $repeat->errors]);
        // Повтор не переписывает происхождение: история первой загрузки остаётся доступной.
        self::assertSame([$first, $first], $this->em->getConnection()->fetchFirstColumn(
            'SELECT import_log_id FROM cash_transaction WHERE company_id = :company',
            ['company' => $this->companyId()],
        ));
        $this->facade->abandonStatementImportLog($first);
        $this->facade->abandonStatementImportLog($second);
    }

    public function testImportLogOfAnotherCompanyCannotBeAttached(): void
    {
        [$other] = $this->createCompanyWithAccount('40702810900000000077');
        $this->em->flush();
        $foreign = $this->facade->startStatementImportLog((string) $other->getId(), 'bank:alfa');
        $this->em->flush();
        $this->facade->abandonStatementImportLog($foreign);

        $this->expectException(StatementImportTargetNotFoundException::class);
        $this->em->wrapInTransaction(fn () => $this->facade->importBankStatementDay($this->companyId(), $this->accountId(), self::SOURCE, $this->day([$this->line('uuid-1', true, '1.00')]), $foreign));
    }

    public function testAlfaImportKeepsCardEvidenceWithoutCreatingCounterparty(): void
    {
        $day = $this->day([new BankStatementLineInput(
            'card-1',
            false,
            '1990.00',
            'RUB',
            new \DateTimeImmutable('today 09:00'),
            'Расчеты через ТУ RU\MOSKVA\HOSTKEY по чеку 25.11.26 по карте 220015++++++5947. MCC7372',
        )]);

        $this->importDay($this->accountId(), self::SOURCE, $day);
        self::assertSame(1, $this->importDay($this->accountId(), self::SOURCE, $day)->skippedDuplicates);
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT card_payment, counterparty_id FROM cash_transaction WHERE company_id = :companyId AND external_id = :externalId',
            ['companyId' => $this->companyId(), 'externalId' => 'card-1'],
        );
        self::assertIsArray($row);
        self::assertSame('HOSTKEY', json_decode((string) $row['card_payment'], true, flags: \JSON_THROW_ON_ERROR)['merchant']);
        self::assertNull($row['counterparty_id']);
    }

    public function testDuplicateWithinDayIsStoredOnce(): void
    {
        $result = $this->importDay($this->accountId(), self::SOURCE, $this->day([
            $this->line('uuid-1', true, '10.00'),
            $this->line('uuid-1', true, '10.00'),
        ]));

        self::assertSame([1, 1], [$result->created, $result->skippedDuplicates]);
        self::assertSame(1, $this->countTransactions());
    }

    public function testLineDeletedByUserIsNotImportedAgain(): void
    {
        $this->importDay($this->accountId(), self::SOURCE, $this->day([
            $this->line('uuid-1', true, '10.00'),
        ]));
        $this->em->getConnection()->executeStatement(
            'UPDATE cash_transaction SET deleted_at = now() WHERE company_id = :companyId',
            ['companyId' => $this->companyId()],
        );

        $result = $this->importDay($this->accountId(), self::SOURCE, $this->day([
            $this->line('uuid-1', true, '10.00'),
        ]));

        self::assertSame([0, 1], [$result->created, $result->skippedDuplicates]);
    }

    public function testForeignCurrencyLineIsCountedAsErrorAndNotStored(): void
    {
        $result = $this->importDay($this->accountId(), self::SOURCE, $this->day([
            $this->line('uuid-usd', true, '10.00', 'USD'),
            $this->line('uuid-rub', true, '10.00', 'rub'),
        ]));

        self::assertSame([1, 0, 1], [$result->created, $result->skippedDuplicates, $result->errors]);
        self::assertSame(1, $this->countTransactions());
    }

    public function testAccountOfAnotherCompanyIsRejected(): void
    {
        [, $foreignAccount] = $this->createCompanyWithAccount('40702810900000000002');
        $this->em->flush();

        $this->expectException(StatementImportTargetNotFoundException::class);

        $this->importDay((string) $foreignAccount->getId(), self::SOURCE, $this->day([
            $this->line('uuid-1', true, '10.00'),
        ]));
    }

    /**
     * Регрессия: старый банковский импорт писал строки без пересчёта
     * `money_account_daily_balance`, и остатки счёта не видели загруженных операций.
     */
    public function testDailyBalancesAreRecalculatedFromFirstLineToToday(): void
    {
        $twoDaysAgo = new \DateTimeImmutable('-2 days 10:00');

        $this->importDay($this->accountId(), self::SOURCE, $this->day([
            $this->line('uuid-in', true, '1000.00', null, $twoDaysAgo),
            $this->line('uuid-out', false, '250.00', null, $twoDaysAgo->modify('+1 hour')),
        ]));

        $balances = $this->em->getConnection()->fetchAllKeyValue(
            'SELECT date::text, closing_balance FROM money_account_daily_balance
             WHERE money_account_id = :accountId AND date >= :from ORDER BY date',
            ['accountId' => $this->accountId(), 'from' => $twoDaysAgo->format('Y-m-d')],
        );
        self::assertSame([
            $twoDaysAgo->format('Y-m-d') => '750.00',
            $twoDaysAgo->modify('+1 day')->format('Y-m-d') => '750.00',
            (new \DateTimeImmutable('today'))->format('Y-m-d') => '750.00',
        ], $balances);
    }

    public function testImportLogIsStartedAndFinishedWithSummary(): void
    {
        $importLogId = $this->facade->startStatementImportLog($this->companyId(), 'bank:alfa');
        $this->em->flush();

        $this->facade->finishStatementImportLog(
            $this->companyId(),
            $importLogId,
            new StatementImportSummary(2, 1, 5, 3, 1, \RuntimeException::class),
        );
        $this->em->flush();
        $this->em->clear();

        $log = $this->em->find(ImportLog::class, $importLogId);
        self::assertInstanceOf(ImportLog::class, $log);
        self::assertSame('bank:alfa', $log->getSource());
        self::assertSame([5, 3, 2], [$log->getCreatedCount(), $log->getSkippedDuplicates(), $log->getErrorsCount()]);
        self::assertNotNull($log->getFinishedAt());
        self::assertSame(
            ['accounts_found' => 2, 'accounts_matched' => 1, 'transactions_created' => 5, 'transactions_skipped_duplicates' => 3, 'error' => \RuntimeException::class],
            json_decode((string) $log->getFileName(), true, 512, \JSON_THROW_ON_ERROR),
        );
    }

    public function testImportLogOfAnotherCompanyIsNotFinished(): void
    {
        [$otherCompany] = $this->createCompanyWithAccount('40702810900000000004');
        $this->em->flush();
        $importLogId = $this->facade->startStatementImportLog((string) $otherCompany->getId(), 'bank:alfa');
        $this->em->flush();

        $this->expectException(StatementImportTargetNotFoundException::class);

        $this->facade->finishStatementImportLog($this->companyId(), $importLogId, new StatementImportSummary(0, 0, 0, 0, 0));
    }

    public function testCallOutsideTransactionIsRejected(): void
    {
        $this->expectException(StatementImportOutsideTransactionException::class);

        $this->facade->importBankStatementDay($this->companyId(), $this->accountId(), self::SOURCE, $this->day([
            $this->line('uuid-1', true, '10.00'),
        ]));
    }

    private function importDay(string $moneyAccountId, string $source, BankStatementDayInput $day): BankStatementDayResult
    {
        return $this->em->wrapInTransaction(
            fn (): BankStatementDayResult => $this->facade->importBankStatementDay($this->companyId(), $moneyAccountId, $source, $day),
        );
    }

    /**
     * @return array{Company, MoneyAccount}
     */
    private function createCompanyWithAccount(string $accountNumber): array
    {
        $companyId = Uuid::uuid4()->toString();
        $owner = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('bank-day-'.$companyId.'@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId($companyId)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->withCurrency('RUB')
            ->build();
        $account->setAccountNumber($accountNumber);
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Общий', ProjectDirection::CODE_GENERAL);
        $center = new FinancialResponsibilityCenter(
            $companyId,
            FinancialResponsibilityCenter::CODE_GENERAL,
            FinancialResponsibilityCenter::NAME_GENERAL,
        );

        $this->em->persist($owner);
        $this->em->persist($company);
        $this->em->persist($account);
        $this->em->persist($project);
        $this->em->persist($center);
        $this->em->persist(new FinancialResponsibilityCenterProject($companyId, $project, $center));

        return [$company, $account];
    }

    /**
     * @param list<BankStatementLineInput> $lines
     */
    private function day(array $lines): BankStatementDayInput
    {
        return new BankStatementDayInput(new \DateTimeImmutable('today'), $lines);
    }

    private function line(
        string $externalId,
        bool $isInflow,
        string $amount,
        ?string $currency = null,
        ?\DateTimeImmutable $occurredAt = null,
    ): BankStatementLineInput {
        return new BankStatementLineInput(
            $externalId,
            $isInflow,
            $amount,
            $currency,
            $occurredAt ?? new \DateTimeImmutable('today 09:00'),
            'Оплата '.$externalId,
        );
    }

    private function countTransactions(): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT count(*) FROM cash_transaction WHERE company_id = :companyId',
            ['companyId' => $this->companyId()],
        );
    }

    private function companyId(): string
    {
        return (string) $this->company->getId();
    }

    private function accountId(): string
    {
        return (string) $this->account->getId();
    }
}
