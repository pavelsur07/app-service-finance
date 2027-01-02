<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Accounts\MoneyAccountDailyBalance;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Страница «Остатки и счета»: оболочка острова, отчёт и пересчёт регистра остатков. */
final class AccountBalancesApiTest extends WebTestCaseBase
{
    private const PAGE = '/finance/reports/account-balances-structured';
    private const API = '/api/cash/account-balances';
    private const RECALCULATE = '/api/cash/account-balances/recalculate';

    public function testAttentionOnlyAtTodayAndCarryForward(): void
    {
        [$client,$company] = $this->signIn(9540);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow'));
        $account = $this->account($company, 'Bank')->setMinimumSafeBalance('30.00');
        $closed = $this->account($company, 'Closed')->setIsActive(false);
        foreach ([$account, $closed] as $a) {
            $this->balance($a, '2024-01-01', '10.00', '0.00', '0.00', '10.00');
        }
        $this->em()->flush();
        foreach ([0, 1] as $ago) {
            $date = $today->modify("-$ago days")->format('Y-m-d');
            $rows = array_column($this->report($client, $date, $date)['currencies'][0]['accounts'], null, 'name');
            self::assertSame(0 === $ago, $rows['Bank']['below_minimum']);
            self::assertSame(0 === $ago, $rows['Bank']['stale']);
            self::assertSame(0 === $ago, $rows['Closed']['closed_balance']);
            $client->request('GET', self::API.'/'.$account->getId().'/daily?from='.$date.'&to='.$date);
            self::assertSame($rows['Bank']['closing'], $this->json($client)['days'][0]['closing']);
        }
    }

    public function testTransfersAreSeparateAndClosedHistorySurvives(): void
    {
        [$client,$company] = $this->signIn(9530);
        $rub = $this->account($company, 'RUB');
        $usd = $this->account($company, 'USD', 'USD');
        $day = new \DateTimeImmutable('2024-01-03');
        $leg = static fn (MoneyAccount $account, CashDirection $direction, string $amount) => CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withCurrency($account->getCurrency())->withDirection($direction)->withAmount($amount)->withOccurredAt($day)->asTransfer()->build();
        $out = $leg($rub, CashDirection::OUTFLOW, '9000.00');
        $in = $leg($usd, CashDirection::INFLOW, '100.00');
        foreach ([$out, $in, new \App\Cash\Entity\Transfer\CashTransfer(Uuid::uuid7()->toString(), $company, $out, $in, 'fx', '0.011111111111111111', 'RUB', 'USD', $day, 'manual_effective')] as $entity) {
            $this->em()->persist($entity);
        }
        $this->balance($rub, '2024-01-03', '9000.00', '0.00', '9000.00', '0.00');
        $this->balance($usd, '2024-01-03', '0.00', '100.00', '0.00', '100.00');
        $this->em()->flush();
        $before = $this->report($client, '2024-01-03', '2024-01-03')['currencies'];
        $client->jsonRequest('POST', '/api/cash/accounts/'.$rub->getId().'/close', [], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
        self::assertResponseIsSuccessful();
        $after = $this->report($client, '2024-01-03', '2024-01-03')['currencies'];
        self::assertSame(array_column($before, 'total'), array_column($after, 'total'));
        $groups = array_column($after, null, 'currency');
        self::assertTrue($groups['RUB']['accounts'][0]['closed']);
        foreach (['RUB' => ['outflow', '9000.00'], 'USD' => ['inflow', '100.00']] as $currency => [$direction,$amount]) {
            $group = $groups[$currency];
            self::assertSame($amount, $group['accounts'][0][$direction]);
            self::assertSame('0.00', $group['total'][$direction]);
            self::assertSame($amount, $group['total']['transfer_'.$direction]);
            self::assertSame('0.00', $group['total']['difference']);
        }
    }

    public function testDailyAndExport(): void
    {
        [$client,$company] = $this->signIn(9531);
        [, $foreign] = $this->company(9532);
        $account = $this->account($company, '=1+1');
        $other = $this->account($foreign, 'Foreign');
        $this->balance($account, '2024-02-02', '11.00', '0.00', '0.00', '11.00');
        $this->em()->flush();
        $query = '?from=2024-02-01&to=2024-02-03';
        foreach (['bad', $other->getId()] as $id) {
            $client->request('GET', self::API.'/'.$id.'/daily'.$query);
            self::assertResponseStatusCodeSame(404);
        }
        $daily = self::API.'/'.$account->getId().'/daily';
        $client->request('GET', $daily.$query);
        self::assertResponseIsSuccessful();
        self::assertSame([['date' => '2024-02-01', 'closing' => '0.00'], ['date' => '2024-02-02', 'closing' => '11.00'], ['date' => '2024-02-03', 'closing' => '11.00']], $this->json($client)['days']);
        foreach ([$daily, self::API.'/export'] as $url) {
            $client->request('GET', $url.'?from=bad');
            self::assertResponseStatusCodeSame(422);
        }
        $client->request('GET', self::API.'/export'.$query);
        self::assertResponseIsSuccessful();
        $response = $client->getResponse();
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response);
        $reader = new \OpenSpout\Reader\XLSX\Reader();
        $path = tempnam(sys_get_temp_dir(), 'cx_test_');
        self::assertNotFalse($path);
        file_put_contents($path, $client->getInternalResponse()->getContent());
        $reader->open($path);
        $values = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                array_push($values, ...$row->toArray());
            }
        }
        $reader->close();
        unlink($path);
        self::assertContains('=1+1', $values);
        self::assertContains(11, $values);
        self::assertNotContains('Foreign', $values);
    }

    public function testAccountsLifecycleAndBalances(): void
    {
        [$client,$company] = $this->signIn(9521);
        $old = $this->account($company, 'USD', 'USD')->setIsDefault(true)->setAccountNumber('old');
        $this->em()->flush();
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')];
        $url = '/api/cash/accounts';
        $today = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d');
        $body = ['type' => 'bank', 'name' => 'Main', 'currency' => 'RUB', 'opening_balance' => '15.00', 'opening_balance_date' => $today, 'is_default' => true, 'account_number' => '12345 67890 12345 67890'];
        $client->jsonRequest('POST', $url, $body, $headers);
        self::assertResponseIsSuccessful();
        $id = $this->json($client)['id'];
        $client->request('GET', $url);
        $rows = array_column($this->json($client)['accounts'], null, 'id');
        self::assertFalse($rows[$old->getId()]['is_default']);
        self::assertSame('12345678901234567890', $rows[$id]['account_number']);
        self::assertSame('15.00', $rows[$id]['balance']);
        $client->request('GET', $url.'?q=Main');
        self::assertSame(['RUB' => '15.00'], $this->json($client)['totals']);
        $report = $this->report($client, $today, $today);
        self::assertSame($rows[$id]['balance'], array_column($report['currencies'], null, 'currency')['RUB']['accounts'][0]['closing']);
        $client->jsonRequest('POST', "$url/$id/close", [], $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('account_not_empty', $this->json($client)['error']['code']);
        $body['opening_balance'] = '0';
        $client->jsonRequest('PUT', "$url/$id", $body, $headers);
        self::assertResponseIsSuccessful();
        $client->jsonRequest('POST', "$url/$id/close", [], $headers);
        self::assertResponseIsSuccessful();
        $client->request('GET', $url);
        $row = array_column($this->json($client)['accounts'], null, 'id')[$id];
        self::assertTrue($row['closed']);
        self::assertFalse($row['is_default']);
        $client->jsonRequest('POST', "$url/$id/reopen", [], $headers);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->json($client)['closed']);
    }

    public function testAccountIsolationAndValidation(): void
    {
        [$client,$company] = $this->signIn(9522);
        [, $foreign] = $this->company(9523);
        $other = $this->account($foreign, 'Foreign');
        $local = $this->account($company, 'Local')->setAccountNumber('old');
        $local->markBankApiSource('test');
        $this->em()->flush();
        $url = '/api/cash/accounts';
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')];
        $body = ['type' => 'bank', 'currency' => 'RUB', 'name' => 'Updated', 'opening_balance' => '0', 'is_default' => false, 'opening_balance_date' => '2024-01-01', 'account_number' => 'old'];
        foreach ([$other->getId(), 'invalid', 'urn:uuid:'.$local->getId()] as $id) {
            foreach (['', '/close', '/reopen'] as $suffix) {
                $client->jsonRequest('' === $suffix ? 'PUT' : 'POST', "$url/$id$suffix", $body, $headers);
                self::assertResponseStatusCodeSame(404);
            }
        }
        $client->jsonRequest('POST', $url, $body, $headers);
        self::assertResponseStatusCodeSame(422);
        $client->jsonRequest('PUT', $url.'/'.$local->getId(), $body, $headers);
        self::assertResponseIsSuccessful();
        $client->jsonRequest('POST', $url.'/'.$local->getId().'/close', [], $headers);
        self::assertSame('account_bank_connected', $this->json($client)['error']['code']);
        $client->jsonRequest('POST', $url, $body);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', $url);
        self::assertSame(['Updated'], array_column($this->json($client)['accounts'], 'name'));
    }

    public function testPageRendersIslandShell(): void
    {
        [$client] = $this->signIn(9501);

        $crawler = $client->request('GET', self::PAGE.'?from=2024-01-01&to=2024-01-05');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#navbar-money.show a.active[href="'.self::PAGE.'"]'));
        self::assertCount(0, $crawler->filter('.content-max table'), 'Таблицу рисует остров, не Twig.');
        $props = json_decode((string) $crawler->filter('[data-island="account-balances"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);
        self::assertNotSame('', $props['csrfToken']);
        self::assertTrue($props['canWrite']);
        self::assertSame(['from' => date('Y-m-01'), 'to' => date('Y-m-d')], $props['defaultPeriod']);
    }

    public function testReportShowsBalancesTurnoversAndTotalsByCurrency(): void
    {
        [$client, $company] = $this->signIn(9502);
        $company->setFinanceLockBefore(new \DateTimeImmutable('2023-12-15'));
        $main = $this->account($company, 'Main RUB');
        $zero = $this->account($company, 'Zero RUB', type: MoneyAccountType::CASH);
        $usd = $this->account($company, 'Cash USD', 'USD', MoneyAccountType::CASH);
        $this->account($company, 'Архивный')->setIsActive(false);
        $this->balance($main, '2023-12-31', '0.00', '100.00', '0.00', '100.00');
        $this->balance($main, '2024-01-05', '100.00', '60.00', '10.00', '150.00');
        $this->balance($usd, '2024-01-05', '75.00', '20.00', '5.00', '90.00');
        $this->balance($usd, '2023-12-31', '75.00', '0.00', '0.00', '75.00');
        $this->operation($main, CashDirection::INFLOW, '60.00', '2024-01-03');
        $this->operation($main, CashDirection::OUTFLOW, '10.00', '2024-01-04');
        $this->operation($usd, CashDirection::INFLOW, '20.00', '2024-01-03');
        $this->operation($usd, CashDirection::OUTFLOW, '5.00', '2024-01-04');
        $this->em()->flush();

        $report = $this->report($client, '2024-01-01', '2024-01-05');

        self::assertSame('150.00', $report['currencies'][0]['closing_by_type']['bank']);
        self::assertSame(['from' => '2024-01-01', 'to' => '2024-01-05'], $report['period']);
        self::assertSame('2023-12-15', $report['recalc_from']);
        self::assertSame([
            [
                'currency' => 'RUB',
                'total' => ['opening' => '100.00', 'inflow' => '60.00', 'outflow' => '10.00', 'closing' => '150.00'],
                'accounts' => [
                    ['id' => $main->getId(), 'name' => 'Main RUB', 'type_label' => 'Банк', 'opening' => '100.00', 'inflow' => '60.00', 'outflow' => '10.00', 'closing' => '150.00', 'gap' => null],
                    ['id' => $zero->getId(), 'name' => 'Zero RUB', 'type_label' => 'Касса', 'opening' => '0.00', 'inflow' => '0.00', 'outflow' => '0.00', 'closing' => '0.00', 'gap' => null],
                ],
            ],
            [
                'currency' => 'USD',
                'total' => ['opening' => '75.00', 'inflow' => '20.00', 'outflow' => '5.00', 'closing' => '90.00'],
                'accounts' => [
                    ['id' => $usd->getId(), 'name' => 'Cash USD', 'type_label' => 'Касса', 'opening' => '75.00', 'inflow' => '20.00', 'outflow' => '5.00', 'closing' => '90.00', 'gap' => null],
                ],
            ],
        ], array_map(static function (array $group): array {
            unset($group['closing_by_type']);
            $group['total'] = array_intersect_key($group['total'], array_flip(['opening', 'inflow', 'outflow', 'closing']));
            $group['accounts'] = array_map(static fn (array $a): array => array_intersect_key($a, array_flip(['id', 'name', 'type_label', 'opening', 'inflow', 'outflow', 'closing', 'gap'])), $group['accounts']);

            return $group;
        }, $report['currencies']));
    }

    /** Остаток на начало — до операций выбранного дня, а не после них. */
    public function testOpeningIsTakenBeforeSelectedDayTransactions(): void
    {
        [$client, $company] = $this->signIn(9503);
        $account = $this->account($company, 'ПАО СБЕРБАНК', openingBalance: '209594.87', openingDate: '2026-01-01');
        $this->balance($account, '2026-01-01', '209594.87', '0.00', '990.00', '208604.87');
        $this->operation($account, CashDirection::OUTFLOW, '990.00', '2026-01-01');
        $this->em()->flush();

        $report = $this->report($client, '2026-01-01', '2026-01-01');

        self::assertSame('2026-01-01', $report['recalc_from'], 'Без закрытого периода — с начала года.');
        $row = $report['currencies'][0]['accounts'][0];
        self::assertSame(['209594.87', '0.00', '990.00', '208604.87', null], [$row['opening'], $row['inflow'], $row['outflow'], $row['closing'], $row['gap']]);
    }

    public function testStaleRegisterIsReportedAndFixedByRecalculation(): void
    {
        [$client, $company] = $this->signIn(9504);
        $account = $this->account($company, 'Счёт');
        $this->balance($account, '2024-01-01', '0.00', '0.00', '0.00', '0.00');
        $this->operation($account, CashDirection::INFLOW, '70.00', '2024-01-03');
        $this->em()->flush();

        $row = $this->report($client, '2024-01-01', '2024-01-05')['currencies'][0]['accounts'][0];
        self::assertSame(['reason' => 'mismatch', 'amount' => '-70.00', 'opening_date' => null], $row['gap']);

        foreach ([1, 2] as $ignored) { // Повтор даёт тот же результат.
            $this->recalculate($client, '2024-01-01', '2024-01-05');
            self::assertResponseStatusCodeSame(204);
        }

        $row = $this->report($client, '2024-01-01', '2024-01-05')['currencies'][0]['accounts'][0];
        self::assertSame(['0.00', '70.00', '70.00', null], [$row['opening'], $row['inflow'], $row['closing'], $row['gap']]);
    }

    /** Начальный остаток введён внутри периода: разница законная, пересчёт её не убирает. */
    public function testInitialBalanceInsidePeriodIsExplained(): void
    {
        [$client, $company] = $this->signIn(9505);
        $account = $this->account($company, 'Новый счёт', openingBalance: '500.00', openingDate: '2024-01-10');
        $this->balance($account, '2024-01-10', '500.00', '30.00', '0.00', '530.00');
        $this->operation($account, CashDirection::INFLOW, '30.00', '2024-01-10');
        $this->em()->flush();

        $row = $this->report($client, '2024-01-01', '2024-01-31')['currencies'][0]['accounts'][0];
        self::assertSame(['0.00', '530.00'], [$row['opening'], $row['closing']]);
        self::assertSame(['reason' => 'initial_balance', 'amount' => '500.00', 'opening_date' => '2024-01-10'], $row['gap']);
    }

    /** Устаревший регистр у нового счёта: в сумме расхождения нет законного начального остатка. */
    public function testMismatchAmountExcludesInitialBalanceInsidePeriod(): void
    {
        [$client, $company] = $this->signIn(9512);
        $account = $this->account($company, 'Новый счёт', openingBalance: '500.00', openingDate: '2024-01-10');
        $this->balance($account, '2024-01-10', '500.00', '0.00', '0.00', '500.00');
        $this->operation($account, CashDirection::INFLOW, '40.00', '2024-01-05');
        $this->operation($account, CashDirection::INFLOW, '30.00', '2024-01-12');
        $this->em()->flush();

        $row = $this->report($client, '2024-01-01', '2024-01-31')['currencies'][0]['accounts'][0];
        self::assertSame(['reason' => 'mismatch', 'amount' => '-30.00', 'opening_date' => null], $row['gap']);
    }

    /** Поступление до начального остатка и расход после него гасят друг друга, но регистр устарел. */
    public function testOffsettingOperationsDoNotHideStaleRegister(): void
    {
        [$client, $company] = $this->signIn(9513);
        $account = $this->account($company, 'Новый счёт', openingBalance: '500.00', openingDate: '2024-01-10');
        $this->balance($account, '2024-01-10', '500.00', '0.00', '0.00', '500.00');
        $this->operation($account, CashDirection::INFLOW, '40.00', '2024-01-05');
        $this->operation($account, CashDirection::OUTFLOW, '40.00', '2024-01-12');
        // Регистра нет вовсе: строка «сходится» в ноль, хотя на конец должно быть 300.
        $this->account($company, 'Без регистра', openingBalance: '300.00', openingDate: '2024-01-10');
        $this->em()->flush();

        $accounts = $this->report($client, '2024-01-01', '2024-01-31')['currencies'][0]['accounts'];
        self::assertSame(
            ['Без регистра' => ['reason' => 'mismatch', 'amount' => '-300.00', 'opening_date' => null], 'Новый счёт' => ['reason' => 'mismatch', 'amount' => '40.00', 'opening_date' => null]],
            array_column($accounts, 'gap', 'name'),
        );
    }

    /** Операции до даты начального остатка регистр не учитывает — это тоже не устаревший регистр. */
    public function testOperationsBeforeInitialBalanceAreExplained(): void
    {
        [$client, $company] = $this->signIn(9506);
        $account = $this->account($company, 'Новый счёт', openingBalance: '500.00', openingDate: '2024-01-10');
        $this->balance($account, '2024-01-10', '500.00', '0.00', '0.00', '500.00');
        $this->operation($account, CashDirection::INFLOW, '40.00', '2024-01-05');
        $this->em()->flush();

        $row = $this->report($client, '2024-01-01', '2024-01-31')['currencies'][0]['accounts'][0];
        self::assertSame(['reason' => 'before_opening', 'amount' => '460.00', 'opening_date' => '2024-01-10'], $row['gap']);

        // Период целиком до начального остатка.
        $row = $this->report($client, '2024-01-01', '2024-01-07')['currencies'][0]['accounts'][0];
        self::assertSame(['reason' => 'before_opening', 'amount' => '-40.00', 'opening_date' => '2024-01-10'], $row['gap']);
    }

    public function testForeignCompanyIsNeitherShownNorRecalculated(): void
    {
        [$client] = $this->signIn(9508);
        [, $foreign] = $this->company(9507);
        $foreignAccount = $this->account($foreign, 'Чужой счёт');
        $this->balance($foreignAccount, '2024-01-01', '0.00', '0.00', '0.00', '0.00');
        $this->operation($foreignAccount, CashDirection::INFLOW, '70.00', '2024-01-01');

        self::assertSame([], $this->report($client, '2024-01-01', '2024-01-05')['currencies']);
        $this->recalculate($client, '2024-01-01', '2024-01-05');
        self::assertResponseStatusCodeSame(204);

        self::assertSame(['0.00'], $this->em()->getConnection()->fetchFirstColumn(
            'SELECT closing_balance FROM money_account_daily_balance WHERE money_account_id = :id',
            ['id' => $foreignAccount->getId()],
        ));
    }

    public function testInvalidPeriodIsRejected(): void
    {
        [$client] = $this->signIn(9509);

        foreach (['', '?from=2024-01-01', '?from=2024-02-31&to=2024-03-01', '?from=2024-02-01&to=2024-01-01'] as $query) {
            $client->request('GET', self::API.$query);
            self::assertResponseStatusCodeSame(422, $query);
            self::assertSame('validation_failed', $this->json($client)['error']['code']);
        }
        $this->recalculate($client, '2024-02-01', '2024-01-01');
        self::assertResponseStatusCodeSame(422);
    }

    public function testRecalculationRequiresCsrfToken(): void
    {
        [$client] = $this->signIn(9510);

        $client->jsonRequest('POST', self::RECALCULATE, ['from' => '2024-01-01', 'to' => '2024-01-05']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('cash_invalid_csrf', $this->json($client)['error']['code']);
    }

    /** Будущее регистр не заполняет: до 9999 года получились бы миллионы строк. */
    public function testRecalculationStopsAtToday(): void
    {
        [$client, $company] = $this->signIn(9511);
        $today = new \DateTimeImmutable('today');
        $account = $this->account($company, 'Счёт', openingBalance: '10.00', openingDate: $today->modify('-2 days')->format('Y-m-d'));
        $this->em()->flush();

        $this->recalculate($client, '9998-01-01', '9999-12-31');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(['3', $today->format('Y-m-d')], array_map(strval(...), array_values((array) $this->em()->getConnection()->fetchAssociative(
            'SELECT COUNT(id) AS days, MAX(date) AS last FROM money_account_daily_balance WHERE money_account_id = :id',
            ['id' => $account->getId()],
        ))));
    }

    /** @return array{KernelBrowser, Company} */
    private function signIn(int $index): array
    {
        $client = static::createClient();
        [$owner, $company] = $this->company($index);
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return [$client, $company];
    }

    /** @return array{User, Company} */
    private function company(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->withRoles(['ROLE_COMPANY_OWNER'])->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);
        $this->em()->flush();

        return [$owner, $company];
    }

    private function account(Company $company, string $name, string $currency = 'RUB', MoneyAccountType $type = MoneyAccountType::BANK, string $openingBalance = '0.00', string $openingDate = '2023-01-01'): MoneyAccount
    {
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName($name)->withCurrency($currency)->withType($type)->build();
        $account->setOpeningBalance($openingBalance);
        $account->setOpeningBalanceDate(new \DateTimeImmutable($openingDate));
        $this->em()->persist($account);

        return $account;
    }

    private function balance(MoneyAccount $account, string $date, string $opening, string $inflow, string $outflow, string $closing): void
    {
        $this->em()->persist(new MoneyAccountDailyBalance(Uuid::uuid7()->toString(), $account->getCompany(), $account, new \DateTimeImmutable($date), $opening, $inflow, $outflow, $closing, $account->getCurrency()));
    }

    private function operation(MoneyAccount $account, CashDirection $direction, string $amount, string $date): void
    {
        $this->em()->persist(CashTransactionBuilder::aCashTransaction()->forCompany($account->getCompany())->withMoneyAccount($account)->withCurrency($account->getCurrency())->withDirection($direction)->withAmount($amount)->withOccurredAt(new \DateTimeImmutable($date))->build());
        $this->em()->flush();
    }

    /** @return array<string, mixed> */
    private function report(KernelBrowser $client, string $from, string $to): array
    {
        $client->request('GET', self::API.'?from='.$from.'&to='.$to);
        self::assertResponseIsSuccessful();

        return $this->json($client);
    }

    private function recalculate(KernelBrowser $client, string $from, string $to): void
    {
        $token = $this->csrfToken($client, 'cash_api');
        $client->jsonRequest('POST', self::RECALCULATE, ['from' => $from, 'to' => $to], ['HTTP_X_CSRF_TOKEN' => $token]);
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client): array
    {
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
