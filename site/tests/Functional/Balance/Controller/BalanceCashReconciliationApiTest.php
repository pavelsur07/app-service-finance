<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Balance\Application\CashReconciliation;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Support\Balance\BalanceCashApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

final class BalanceCashReconciliationApiTest extends WebTestCaseBase
{
    use BalanceCashApi;

    private const string URL = self::CASH.'/reconciliation';

    public function testAutomationIsEnabledInOwnNameOnlyAfterOpening(): void
    {
        [$client, $company] = $this->cashStarted(false);
        $url = self::CASH.'/automation';
        $this->fails($client, 422, 'balance_validation_failed', 'POST', $url, ['revision' => 0, 'enabled' => true]);
        $this->chart($company);
        $this->ok($client, 'POST', $url, ['revision' => 0, 'enabled' => true]);
        $state = $this->ok($client, 'GET', self::CASH)['state'];
        self::assertSame([1, true, true], [$state['revision'], $state['enabled'], $state['mine']]);
        $this->fails($client, 409, 'balance_conflict', 'POST', $url, ['revision' => 0, 'enabled' => false]);
        $this->ok($client, 'POST', $url, ['revision' => 1, 'enabled' => false]);
        self::assertFalse($this->ok($client, 'GET', self::CASH)['state']['enabled']);
    }

    public function testPresetPreviewsAppliesAndUndoes(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $other = $this->moneyAccount($company, 'Второй банк');
        $owner = $this->category($company, 'Вклад', PaymentPlanType::INFLOW, 'FIN_IN_OWNER_CONTRIBUTION');
        $payment = $this->payment($bank, '123.45', '2026-08-03', $owner, null, CashDirection::INFLOW);
        $money = 'money:'.$bank->getId();
        $category = 'category:in:'.$owner->getId();
        $rows = array_column($this->ok($client, 'GET', self::CASH.'/rules')['rows'], null, 'key');
        // Заранее выбирается только вклад собственника: банков два, какой основной — решает владелец.
        self::assertSame([$category => $accounts['ACC_CONTRIBUTED']], array_filter(array_column($rows, 'suggested', 'key')));

        $changes = [['key' => $money, 'accountId' => 'create'], ['key' => $category, 'accountId' => $accounts['ACC_CONTRIBUTED']]];
        $preview = $this->ok($client, 'POST', self::CASH.'/preset/preview', ['revision' => 0, 'changes' => $changes]);
        self::assertSame([1, 0, '12345', '0'], [$preview['ready'], $preview['missing'], $preview['inflow'], $preview['outflow']]);
        self::assertSame(['12345', '12345'], array_column($preview['effects'], 'after'));
        self::assertSame([], $this->savedRules($company));

        $apply = ['revision' => 0, 'changes' => $changes, 'digest' => $preview['digest']];
        $this->em()->getConnection()->update('cash_transaction', ['amount' => '90'], ['id' => $payment->getId()]);
        $this->fails($client, 409, 'balance_conflict', 'POST', self::CASH.'/preset/apply', $apply);
        $apply['digest'] = $this->ok($client, 'POST', self::CASH.'/preset/preview', ['revision' => 0, 'changes' => $changes])['digest'];
        $this->ok($client, 'POST', self::CASH.'/preset/apply', $apply);
        self::assertSame([$money, $category], array_keys($this->savedRules($company)));
        self::assertTrue($this->ok($client, 'GET', self::CASH)['state']['undo']);
        $rows = array_column($this->ok($client, 'GET', self::CASH.'/rules')['rows'], null, 'key');
        self::assertSame(['preset', 'none'], [$rows[$category]['origin'], $rows['money:'.$other->getId()]['origin']]);

        $this->ok($client, 'POST', self::CASH.'/preset/undo', ['revision' => 1]);
        self::assertSame([], $this->savedRules($company));
        // Созданный счёт остался: второй раз создать его нельзя.
        $rows = array_column($this->ok($client, 'GET', self::CASH.'/rules')['rows'], null, 'key');
        self::assertFalse($rows[$money]['create']);
        $this->fails($client, 422, 'balance_validation_failed', 'POST', self::CASH.'/preset/undo', ['revision' => 2]);
    }

    public function testPresetIsRefusedForTakenAccountsStaleSettingsAndRunningAutomation(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $url = self::CASH.'/preset/preview';
        $twice = array_map(fn (string $name): array => ['key' => 'money:'.$this->moneyAccount($company, $name)->getId(), 'accountId' => $accounts['ACC_MAIN_BANK']], ['Банк А', 'Банк Б']);
        $this->fails($client, 422, 'balance_validation_failed', 'POST', $url, ['revision' => 0, 'changes' => $twice]);
        $this->fails($client, 409, 'balance_conflict', 'POST', $url, ['revision' => 7, 'changes' => [$twice[0]]]);
        $digest = $this->ok($client, 'POST', $url, ['revision' => 0, 'changes' => [$twice[0]]])['digest'];
        self::assertNotSame('', $digest);
        $this->ok($client, 'POST', self::CASH.'/automation', ['revision' => 0, 'enabled' => true]);
        $digest = $this->ok($client, 'POST', $url, ['revision' => 1, 'changes' => [$twice[0]]])['digest'];
        $this->fails($client, 422, 'balance_validation_failed', 'POST', self::CASH.'/preset/apply', ['revision' => 1, 'changes' => [$twice[0]], 'digest' => $digest]);
        self::assertSame([], $this->savedRules($company));
    }

    public function testReconcilesTransfersAndBreaksProblemsDown(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $owner = $this->category($company, 'Вклад', PaymentPlanType::INFLOW);
        $goods = $this->category($company, 'Поставщики');
        $income = $this->payment($bank, '100', '2026-08-03', $owner, null, CashDirection::INFLOW);
        $unassigned = $this->payment($bank, '30', '2026-08-04', $goods);
        $this->rules($company, ['money:'.$bank->getId() => $accounts['ACC_MAIN_BANK'], 'category:in:'.$owner->getId() => $accounts['ACC_CONTRIBUTED']]);
        $url = self::URL.'?date=2026-08-31';

        $report = $this->ok($client, 'GET', $url);
        self::assertSame([2, 2, 0, 1, 0, 0, 1, 1, 0], $this->numbers($report));
        self::assertSame([false, true, false], [$report['matched'], $report['openingOk'], $report['manual']]);
        self::assertSame(['Расчётный счёт', '0', '0', '7000', '0', '-7000'], array_slice(array_values($report['accounts'][0]), 0, 6));
        self::assertSame([$income->getId(), $unassigned->getId()], array_column($report['issues'], 'id'));
        $original = self::getContainer()->get(CashReconciliation::class)->report((string) $company->getId(), '2026-08-31');
        self::assertSame([$original['digest'], $original['matched'], count($original['ready'])], [$report['digest'], $report['matched'], $report['batch']]);

        $transfer = ['date' => '2026-08-31', 'digest' => $report['digest']];
        $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL.'/transfer', $transfer);
        $this->ok($client, 'POST', self::CASH.'/automation', ['revision' => 1, 'enabled' => true]);
        $this->fails($client, 409, 'balance_conflict', 'POST', self::URL.'/transfer', $transfer);
        $transfer['digest'] = $this->ok($client, 'GET', $url)['digest'];
        self::assertSame(['queued' => 1], $this->ok($client, 'POST', self::URL.'/transfer', $transfer));
        self::assertSame([2, 2, 0, 1, 0, 1, 0, 0, 0], $this->numbers($this->ok($client, 'GET', $url)));

        $this->process($company, $income);
        $this->ok($client, 'POST', self::CASH.'/assignments', $this->assignment(2, 'category', $goods, null, [(string) $unassigned->getId()], $accounts['ACC_AP_SUPPLIERS']));
        // Поставщикам не должны: проводка увела бы счёт в минус.
        $this->ok($client, 'POST', self::URL.'/transfer', ['date' => '2026-08-31', 'digest' => $this->ok($client, 'GET', $url)['digest']]);
        $this->process($company, $unassigned);
        self::assertSame([2, 1, 0, 0, 1, 0, 1, 1, 0], $this->numbers($this->ok($client, 'GET', $url)));
        self::assertSame(1, $this->ok($client, 'GET', self::CASH)['failed']);

        $this->em()->getConnection()->update('cash_transaction', ['deleted_at' => '2026-09-01'], ['id' => $unassigned->getId()]);
        $this->em()->getConnection()->executeStatement('UPDATE balance_cash_sources SET failure=NULL,due=NULL WHERE source_id=?', [$unassigned->getId()]);
        $report = $this->ok($client, 'GET', $url);
        self::assertSame([true, []], [$report['matched'], $report['issues']]);
        self::assertSame('10000', $report['accounts'][0]['actual']);

        // Правило изменилось: прежний документ заменят.
        $this->ok($client, 'PUT', self::CASH.'/rules', ['revision' => 3, 'changes' => [['key' => 'category:in:'.$owner->getId(), 'accountId' => $accounts['ACC_SHORT_LOANS']]]]);
        self::assertSame([1, 1, 0, 0, 0, 0, 1, 1, 1], $this->numbers($this->ok($client, 'GET', $url)));
    }

    public function testKeepsEveryWarningOfTheFormerPage(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $bank->setOpeningBalance('50');
        $late = $this->moneyAccount($company, 'Новый банк');
        $late->setOpeningBalance('17');
        $late->setOpeningBalanceDate(new \DateTimeImmutable('2026-08-10'));
        $foreign = $this->moneyAccount($company, 'Валютный', 'USD');
        $this->em()->flush();
        $this->payment($foreign, '5', '2026-08-05');
        $out = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($this->managed($company))->withMoneyAccount($bank)->withAmount('10')->withOccurredAt(new \DateTimeImmutable('2026-08-05'))->asTransfer()->build();
        $in = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($this->managed($company))->withMoneyAccount($foreign)->withAmount('1')->withCurrency('USD')->withOccurredAt(new \DateTimeImmutable('2026-08-05'))->withDirection(CashDirection::INFLOW)->asTransfer()->build();
        $exchange = new CashTransfer(Uuid::uuid7()->toString(), $this->managed($company), $out, $in, 'exchange', '0.1', 'RUB', 'USD', $out->getOccurredAt(), CashTransfer::RATE_SOURCE_MANUAL_EFFECTIVE);
        foreach ([$out, $in, $exchange] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->rules($company, ['money:'.$bank->getId() => $accounts['ACC_MAIN_BANK']]);
        $line = static fn (string $code): array => ['accountId' => $accounts[$code], 'direction' => 'increase', 'amount' => '1'];
        $this->ok($client, 'POST', '/api/balance/documents', [
            'requestKey' => Uuid::uuid7()->toString(), 'kind' => 'operation', 'date' => '2026-08-06', 'reason' => 'Вручную', 'version' => null, 'post' => true, 'confirmZero' => false,
            'lines' => [$line('ACC_MAIN_BANK'), $line('ACC_CONTRIBUTED')],
        ]);

        $report = $this->ok($client, 'GET', self::URL.'?date=2026-08-31');

        self::assertSame([false, true, 1], [$report['openingOk'], $report['manual'], $report['outside']]);
        $rows = array_column($report['accounts'], null, 'name');
        self::assertSame(['5000', '0'], [$rows['Расчётный счёт']['opening'], $rows['Расчётный счёт']['initial']]);
        self::assertSame([null, 'Ввод ДДС '.$late->getId(), '2026-08-10', '1700'], [$rows['Новый банк']['actual'], $rows['Новый банк']['reference'], $rows['Новый банк']['opened'], $rows['Новый банк']['entry']]);
        self::assertSame([true, false], [$rows['Расчётный счёт']['entered'], $rows['Новый банк']['entered']]);
        self::assertSame([['id' => $exchange->getId(), 'reference' => 'Обмен ДДС '.$exchange->getId(), 'date' => '2026-08-05', 'amount' => '-1000']], $report['exchanges']);
        self::assertStringContainsString('Проведите вручную', array_column($report['issues'], 'text', 'id')[$exchange->getId()]);
        $this->fails($client, 422, 'balance_validation_failed', 'GET', self::URL.'?date=2026-07-31');
        $this->fails($client, 422, 'balance_validation_failed', 'GET', self::URL.'?date=вчера');
    }

    public function testAnotherOwnersAutomationBlocksTheTransfer(): void
    {
        [$client, $company] = $this->cashStarted();
        $this->rules($company, [], Uuid::uuid7()->toString());
        $state = $this->ok($client, 'GET', self::CASH)['state'];
        self::assertSame([true, false], [$state['enabled'], $state['mine']]);
        $digest = $this->ok($client, 'GET', self::URL.'?date=2026-08-31')['digest'];
        $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL.'/transfer', ['date' => '2026-08-31', 'digest' => $digest]);
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<int>
     */
    private function numbers(array $report): array
    {
        return array_map(static fn (string $key): int => $report[$key], ['total', 'missing', 'outside', 'unassigned', 'failed', 'processing', 'ready', 'batch', 'replace']);
    }
}
