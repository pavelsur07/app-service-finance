<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Company\Security\AccessLevel;
use App\Tests\Support\Balance\BalanceCashApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

final class BalanceCashReviewApiTest extends WebTestCaseBase
{
    use BalanceCashApi;

    public function testGroupsOperationsByDirectionArticleAndParty(): void
    {
        [$client, $company] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $goods = $this->category($company, 'Поставщики');
        $tax = $this->category($company, 'Налоги');
        $a = $this->party($company, 'ООО А');
        $b = $this->party($company, 'ООО Б');
        $this->payment($bank, '10.10', '2026-08-03', $goods, $a);
        $last = $this->payment($bank, '20.20', '2026-08-09', $goods, $a);
        $this->payment($bank, '5', '2026-08-06', $goods, $b);
        $split = $this->payment($bank, '30', '2026-08-05', $goods, $b);
        $splits = [];
        foreach ([[$goods, '18'], [$tax, '12']] as [$category, $amount]) {
            $splits[] = new CashTransactionSplit($split, $category, $amount, CashTransactionSplitSource::MANUAL);
        }
        $split->replaceSplits($splits);
        $this->em()->flush();
        $noArticle = $this->payment($bank, '7', '2026-08-02');

        $view = $this->ok($client, 'GET', self::CASH);

        self::assertSame([5, 4, 0], [$view['operations'], $view['groupsTotal'], $view['failed']]);
        self::assertSame([
            ['Поставщики', 'ООО А', 2, '3030', 4, '5330'],
            ['Поставщики', 'ООО Б', 2, '2300', 4, '5330'],
            ['Налоги', 'ООО Б', 1, '1200', 1, '1200'],
            [null, null, 1, '700', 1, '700'],
        ], array_map(static fn (array $g): array => [$g['category'], $g['party'], $g['count'], $g['amount'], $g['articleCount'], $g['articleAmount']], $view['groups']));
        self::assertSame($last->getId(), $view['groups'][0]['operations'][0]['id']);
        self::assertSame($noArticle->getId(), $view['groups'][3]['operations'][0]['id']);
        self::assertSame([['id' => $bank->getId(), 'name' => 'Расчётный счёт', 'operations' => 5]], $view['unlinked']);
        self::assertSame([0, false, false, true, '2026-08-01', 'RUB', 2, false], [$view['state']['revision'], $view['state']['enabled'], $view['state']['mine'], $view['state']['initialized'], $view['state']['startDate'], $view['state']['currency'], $view['state']['digits'], $view['state']['undo']]);
        self::assertCount(1, $this->ok($client, 'GET', self::CASH.'?groups=1')['groups']);
        self::assertSame(5, $this->ok($client, 'GET', self::CASH.'/reconciliation?date='.$view['state']['today'])['unassigned']);
    }

    public function testGroupKeepsOnlyTheLastHundredOperations(): void
    {
        [$client, $company] = $this->cashStarted();
        $payment = $this->payment($this->moneyAccount($company), '1', '2026-08-03', $this->category($company, 'Поставщики'));
        $columns = implode(',', array_diff($this->em()->getConnection()->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_name='cash_transaction' AND is_generated='NEVER'"), ['id', 'occurred_at', 'external_id']));
        $this->em()->getConnection()->executeStatement("INSERT INTO cash_transaction (id,occurred_at,$columns) SELECT gen_random_uuid(), DATE '2026-08-04'+(n/50), $columns FROM cash_transaction, generate_series(1,104) n WHERE id=?", [$payment->getId()]);

        $group = $this->ok($client, 'GET', self::CASH)['groups'][0];

        self::assertSame([105, '10500', 100, '2026-08-06'], [$group['count'], $group['amount'], count($group['operations']), $group['operations'][0]['date']]);
        self::assertNotContains($payment->getId(), array_column($group['operations'], 'id'));
    }

    public function testNamesTheActiveRuleThatAWiderAssignmentWouldReplace(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $goods = $this->category($company, 'Поставщики');
        $party = $this->party($company, 'Партнёр');
        $bank = $this->moneyAccount($company);
        $this->payment($bank, '10', '2026-08-03', $goods);
        $this->payment($bank, '20.50', '2026-08-04', $goods);
        $lost = $this->payment($bank, '5', '2026-08-05', $goods, $party);
        $article = 'category:out:'.$goods->getId();
        // У партнёра исключение с недоступным счётом: операция в «Разборе», хотя правило статьи действует.
        $this->rules($company, [$article => $accounts['ACC_AP_SUPPLIERS'], 'party:'.$party->getId().':out:'.$goods->getId() => Uuid::uuid7()->toString()]);

        $view = $this->ok($client, 'GET', self::CASH);

        self::assertSame([$lost->getId()], array_column($view['groups'][0]['operations'], 'id'));
        self::assertSame(1, $view['groups'][0]['articleCount']);
        self::assertSame([['key' => $article, 'accountId' => $accounts['ACC_AP_SUPPLIERS'], 'operations' => 2, 'amount' => '3050']], $view['rules']);
    }

    public function testSkipsOperationsThatDoNotNeedAnAccount(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $foreign = $this->moneyAccount($company, 'Валютный', 'USD');
        $late = $this->moneyAccount($company, 'Новый банк');
        $late->setOpeningBalanceDate(new \DateTimeImmutable('2026-10-01'));
        $goods = $this->category($company, 'Поставщики');
        $rent = $this->category($company, 'Аренда');
        $this->payment($foreign, '10', '2026-08-03', $goods);
        $this->payment($late, '10', '2026-09-03', $goods);
        $this->payment($bank, '10', '2026-07-03', $goods);
        $this->payment($bank, '10', '2026-08-03', $rent);
        $this->rules($company, ['category:out:'.$rent->getId() => $accounts['ACC_AP_SUPPLIERS']]);

        $view = $this->ok($client, 'GET', self::CASH);

        self::assertSame([0, 0, []], [$view['operations'], $view['groupsTotal'], $view['groups']]);
    }

    public function testBrokenRuleIsReplacedOnItsOwnLevelAndDoesNotShadowAWiderOne(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $goods = $this->category($company, 'Поставщики');
        $a = $this->party($company, 'ООО А');
        $payment = $this->payment($bank, '10', '2026-08-03', $goods, $a);
        $suffix = ':out:'.$goods->getId();
        $archived = $accounts['ACC_SHORT_LOANS'];
        $this->em()->getConnection()->executeStatement('UPDATE balance_accounts SET is_archived=true WHERE id=?', [$archived]);
        foreach (['tx:'.$payment->getId().':'.$a->getId().$suffix => 'operation', 'party:'.$a->getId().$suffix => 'party', 'category'.$suffix => 'category'] as $key => $level) {
            $this->rules($company, [$key => $archived]);
            self::assertSame($level, $this->ok($client, 'GET', self::CASH)['groups'][0]['broken']);
        }

        // Правило операции со сломанным счётом точнее правила статьи: назначение статье должно его убрать.
        $this->rules($company, ['tx:'.$payment->getId().':'.$a->getId().$suffix => $archived]);
        $result = $this->ok($client, 'POST', self::CASH.'/assignments', $this->assignment(1, 'category', $goods, $a, [(string) $payment->getId()], $accounts['ACC_AP_SUPPLIERS']));

        self::assertSame(['category'.$suffix => $accounts['ACC_AP_SUPPLIERS']], $this->savedRules($company));
        self::assertFalse($result['undoable']);
        self::assertSame(0, $this->ok($client, 'GET', self::CASH)['operations']);
    }

    public function testAssignsThreeScopesAndUndoesWhileAutomationIsOff(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $goods = $this->category($company, 'Поставщики');
        $a = $this->party($company, 'ООО А');
        $b = $this->party($company, 'ООО Б');
        $first = (string) $this->payment($bank, '10', '2026-08-03', $goods, $a)->getId();
        $second = (string) $this->payment($bank, '20', '2026-08-04', $goods, $a)->getId();
        $this->payment($bank, '30', '2026-08-05', $goods, $b);
        $target = $accounts['ACC_AP_SUPPLIERS'];
        $suffix = ':out:'.$goods->getId();

        $result = $this->ok($client, 'POST', self::CASH.'/assignments', $this->assignment(0, 'operation', $goods, $a, [$first], $target));
        self::assertSame(['revision' => 1, 'enabled' => false, 'queued' => 0, 'past' => 1, 'undoable' => true], $result);
        self::assertSame(['tx:'.$first.':'.$a->getId().$suffix => $target], $this->savedRules($company));
        self::assertSame(2, $this->ok($client, 'GET', self::CASH)['operations']);
        $this->ok($client, 'POST', self::CASH.'/assignments', $this->assignment(1, 'operation', $goods, $a, [$first], null));
        self::assertSame([], $this->savedRules($company));

        $result = $this->ok($client, 'POST', self::CASH.'/assignments', $this->assignment(2, 'party', $goods, $a, [$first, $second], $target));
        self::assertSame([3, 2], [$result['revision'], $result['past']]);
        self::assertSame(['party:'.$a->getId().$suffix => $target], $this->savedRules($company));

        $result = $this->ok($client, 'POST', self::CASH.'/assignments', $this->assignment(3, 'category', $goods, $a, [$first], $target));
        self::assertSame(1, $result['past'], 'Ждала только операция другого контрагента.');
        self::assertSame(0, $this->ok($client, 'GET', self::CASH)['operations']);
    }

    public function testRefusesWrongAssignments(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $sales = $this->category($company, 'Выплаты', PaymentPlanType::INFLOW);
        $goods = $this->category($company, 'Поставщики');
        $wb = $this->party($company, 'РВБ');
        $payment = $this->payment($bank, '10', '2026-08-03', $sales, $wb, CashDirection::INFLOW);
        $id = (string) $payment->getId();
        $url = self::CASH.'/assignments';
        $valid = $this->assignment(0, 'party', $sales, $wb, [$id], $accounts['ACC_AR_WB'], true);

        $this->fails($client, 422, 'balance_validation_failed', 'POST', $url, ['scope' => 'category'] + $valid);
        $this->fails($client, 422, 'balance_validation_failed', 'POST', $url, ['accountId' => $accounts['ACC_MAIN_BANK']] + $valid);
        $this->fails($client, 422, 'balance_validation_failed', 'POST', $url, ['partyId' => null] + $valid);
        $this->fails($client, 422, 'balance_validation_failed', 'POST', $url, ['categoryId' => null] + $valid);
        $this->fails($client, 422, 'balance_validation_failed', 'POST', $url, ['sourceIds' => []] + $valid);
        $this->fails($client, 422, 'balance_validation_failed', 'POST', $url, ['sourceIds' => array_map(static fn (): string => Uuid::uuid7()->toString(), range(1, 101))] + $valid);
        $this->fails($client, 409, 'balance_conflict', 'POST', $url, ['revision' => 5] + $valid);
        $this->fails($client, 409, 'balance_conflict', 'POST', $url, ['categoryId' => $goods->getId()] + $valid);
        self::assertSame([], $this->savedRules($company));

        $this->ok($client, 'POST', $url, $valid);
        self::assertSame(['party:'.$wb->getId().':in:'.$sales->getId() => $accounts['ACC_AR_WB']], $this->savedRules($company));
    }

    public function testCountsQueuedAndUnregisteredOperations(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $goods = $this->category($company, 'Поставщики');
        $past = $this->payment($bank, '10', '2026-08-03', $goods);
        $this->ok($client, 'POST', self::CASH.'/automation', ['revision' => 0, 'enabled' => true]);
        $new = $this->payment($bank, '20', '2026-08-04', $goods);
        $this->process($company, $new);

        $result = $this->ok($client, 'POST', self::CASH.'/assignments', $this->assignment(1, 'category', $goods, null, [(string) $past->getId()], $accounts['ACC_AP_SUPPLIERS']));

        self::assertSame(['revision' => 2, 'enabled' => true, 'queued' => 1, 'past' => 1, 'undoable' => false], $result);
    }

    public function testShowsOneOperationWithItsAssignments(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $goods = $this->category($company, 'Поставщики');
        $payment = $this->payment($bank, '10.50', '2026-08-03', $goods, $this->party($company, 'ООО А'));
        $url = self::CASH.'/operations/'.$payment->getId();

        $view = $this->ok($client, 'GET', $url);
        self::assertSame(['Нет связи с денежным счетом.', true, [], null], [$view['status'], $view['editable'], $view['lines'], $view['parts'][0]['accountId']]);

        $this->rules($company, ['money:'.$bank->getId() => $accounts['ACC_MAIN_BANK'], 'category:out:'.$goods->getId() => $accounts['ACC_AP_SUPPLIERS']]);
        $view = $this->ok($client, 'GET', $url);
        self::assertSame(['Готово к проведению', '1050', 'ООО А', 'Расчётный счёт', null], [$view['status'], $view['amount'], $view['party'], $view['account'], $view['documentId']]);
        self::assertSame([['decrease', '1050'], ['decrease', '1050']], array_map(static fn (array $l): array => [$l['direction'], $l['amount']], $view['lines']));
        self::assertSame(['Поставщики', $accounts['ACC_AP_SUPPLIERS'], 'category', false], [$view['parts'][0]['category'], $view['parts'][0]['accountId'], $view['parts'][0]['level'], $view['parts'][0]['broken']]);

        $this->em()->getConnection()->update('cash_transaction', ['occurred_at' => '2026-07-01'], ['id' => $payment->getId()]);
        self::assertSame(['Операция до начала учета.', false], array_values(array_intersect_key($this->ok($client, 'GET', $url), ['status' => 0, 'editable' => 0])));
    }

    public function testRulesTableShowsCountsOriginAndUnavailableRules(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company);
        $goods = $this->category($company, 'Поставщики');
        $both = $this->category($company, 'Прочее', null);
        $sales = $this->category($company, 'Продажи', PaymentPlanType::INFLOW, 'OP_IN_CUSTOMERS');
        $a = $this->party($company, 'ООО А');
        $gone = $this->party($company, 'ООО Ушло');
        $first = $this->payment($bank, '10', '2026-08-03', $goods, $a);
        $this->payment($bank, '10', '2026-08-04', $goods);
        $this->payment($bank, '10', '2026-08-05', $goods);
        $single = $this->payment($bank, '10', '2026-08-06', $goods);
        $out = ':out:'.$goods->getId();
        $payables = $accounts['ACC_AP_SUPPLIERS'];
        $this->rules($company, ['category'.$out => $payables, 'party:'.$a->getId().$out => $payables, 'party:'.$gone->getId().$out => $payables, 'tx:'.$single->getId().':'.$out => $payables]);
        $this->em()->getConnection()->update('counterparty', ['is_archived' => 1], ['id' => $gone->getId()]);

        $view = $this->ok($client, 'GET', self::CASH.'/rules');
        $rows = array_column($view['rows'], null, 'key');

        self::assertSame([1, 1], [$view['revision'], $view['single']]);
        self::assertSame(['money', 4, 'none', true], [$rows['money:'.$bank->getId()]['section'], $rows['money:'.$bank->getId()]['operations'], $rows['money:'.$bank->getId()]['origin'], $rows['money:'.$bank->getId()]['create']]);
        self::assertSame([2, 'manual', null], [$rows['category'.$out]['operations'], $rows['category'.$out]['origin'], $rows['category'.$out]['unavailable']]);
        self::assertSame([1, 'category'.$out, null], [$rows['party:'.$a->getId().$out]['operations'], $rows['party:'.$a->getId().$out]['parent'], $rows['party:'.$a->getId().$out]['unavailable']]);
        self::assertSame('party', $rows['party:'.$gone->getId().$out]['unavailable']);
        self::assertSame(['in', 'out'], [$rows['category:in:'.$both->getId()]['section'], $rows['category:out:'.$both->getId()]['section']]);
        $payouts = $rows['category:in:'.$sales->getId()];
        self::assertTrue($payouts['marketplaces']);
        self::assertSame([], array_intersect($payouts['options'], [$accounts['ACC_AR_WB'], $accounts['ACC_AR_OZON']]));

        // Недоступное правило можно удалить; счёт в архиве помечен у своей строки.
        $this->ok($client, 'PUT', self::CASH.'/rules', ['revision' => 1, 'changes' => [['key' => 'party:'.$gone->getId().$out, 'accountId' => null]]]);
        $this->em()->getConnection()->executeStatement('UPDATE balance_accounts SET is_archived=true WHERE id=?', [$payables]);
        $rows = array_column($this->ok($client, 'GET', self::CASH.'/rules')['rows'], null, 'key');
        self::assertArrayNotHasKey('party:'.$gone->getId().$out, $rows);
        self::assertSame('account', $rows['category'.$out]['unavailable']);
        self::assertSame(1, $rows['party:'.$a->getId().$out]['operations']);
        self::assertNotNull($first->getId());
    }

    public function testBatchOfRulesIsSavedAsAWholeOrNotAtAll(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $bank = $this->moneyAccount($company, 'Банк А');
        $other = $this->moneyAccount($company, 'Банк Б');
        $goods = 'category:out:'.$this->category($company, 'Поставщики')->getId();
        $sales = 'category:in:'.$this->category($company, 'Продажи', PaymentPlanType::INFLOW)->getId();
        $save = static fn (int $revision, array $changes): array => ['revision' => $revision, 'changes' => array_map(static fn (string $key, ?string $id): array => ['key' => $key, 'accountId' => $id], array_keys($changes), $changes)];
        $url = self::CASH.'/rules';
        $before = $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_accounts WHERE company_id=?', [$company->getId()]);

        $error = $this->fails($client, 422, 'balance_validation_failed', 'PUT', $url, $save(0, ['money:'.$bank->getId() => 'create', $goods => $accounts['ACC_AP_SUPPLIERS'], $sales => $accounts['ACC_AR_WB']]));
        self::assertSame([$sales], array_keys($error['fields']));
        // Дубль денежного счёта назван у обеих строк.
        $error = $this->fails($client, 422, 'balance_validation_failed', 'PUT', $url, $save(0, ['money:'.$bank->getId() => $accounts['ACC_MAIN_BANK'], 'money:'.$other->getId() => $accounts['ACC_MAIN_BANK']]));
        self::assertCount(2, $error['fields']);
        $this->fails($client, 422, 'balance_validation_failed', 'PUT', $url, $save(0, ['tx:'.Uuid::uuid7()->toString().'::out:'.substr($goods, 13) => $accounts['ACC_AP_SUPPLIERS']]));
        $this->fails($client, 422, 'balance_validation_failed', 'PUT', $url, ['revision' => 0, 'changes' => [['key' => $sales, 'accountId' => $accounts['ACC_AR_WB']], ['key' => $sales, 'accountId' => $accounts['ACC_AR_BUYERS'] ?? $accounts['ACC_AP_SUPPLIERS']]]]);
        self::assertSame([], $this->savedRules($company));
        self::assertSame($before, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_accounts WHERE company_id=?', [$company->getId()]));

        self::assertSame(['revision' => 1], $this->ok($client, 'PUT', $url, $save(0, ['money:'.$bank->getId() => 'create', $goods => $accounts['ACC_AP_SUPPLIERS']])));
        $created = $this->em()->getConnection()->fetchOne('SELECT id FROM balance_accounts WHERE company_id=? AND code=?', [$company->getId(), 'DDS_'.$bank->getId()]);
        self::assertSame(['money:'.$bank->getId() => $created, $goods => $accounts['ACC_AP_SUPPLIERS']], $this->savedRules($company));
        $this->fails($client, 409, 'balance_conflict', 'PUT', $url, $save(0, [$goods => null]));
        // Занятый счёт второму счёту ДДС не достаётся.
        $error = $this->fails($client, 422, 'balance_validation_failed', 'PUT', $url, $save(1, ['money:'.$other->getId() => $created]));
        self::assertSame(['money:'.$other->getId()], array_keys($error['fields']));
    }

    public function testExceptionForAPartyCanBeAddedBeforeTheFirstPayment(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $sales = $this->category($company, 'Выплаты площадок', PaymentPlanType::INFLOW, 'OP_IN_CUSTOMERS');
        $key = 'party:'.$this->party($company, 'РВБ')->getId().':in:'.$sales->getId();
        foreach (['ACC_AR_WB', 'ACC_AR_OZON'] as $revision => $code) {
            $this->ok($client, 'PUT', self::CASH.'/rules', ['revision' => $revision, 'changes' => [['key' => $key, 'accountId' => $accounts[$code]]]]);
            self::assertSame([$key => $accounts[$code]], $this->savedRules($company));
        }
    }

    public function testForeignObjectsAreRefused(): void
    {
        [$client, $company, $accounts] = $this->cashStarted();
        $goods = $this->category($company, 'Поставщики');
        $payment = $this->payment($this->moneyAccount($company), '10', '2026-08-03', $goods);
        $stranger = $this->newCompany();
        $this->book($stranger);
        $foreign = $this->chart($stranger);
        $foreignGoods = $this->category($stranger, 'Чужие');
        $foreignPayment = $this->payment($this->moneyAccount($stranger), '10', '2026-08-03', $foreignGoods);
        $rule = static fn (string $key, string $account): array => ['revision' => 0, 'changes' => [['key' => $key, 'accountId' => $account]]];
        $url = self::CASH.'/rules';

        $this->fails($client, 404, 'balance_not_found', 'GET', self::CASH.'/operations/'.$foreignPayment->getId());
        $this->fails($client, 422, 'balance_validation_failed', 'PUT', $url, $rule('category:out:'.$goods->getId(), $foreign['ACC_AP_SUPPLIERS']));
        $this->fails($client, 422, 'balance_validation_failed', 'PUT', $url, $rule('category:out:'.$foreignGoods->getId(), $accounts['ACC_AP_SUPPLIERS']));
        $this->fails($client, 422, 'balance_validation_failed', 'PUT', $url, $rule('party:'.$this->party($stranger, 'Чужой')->getId().':out:'.$goods->getId(), $accounts['ACC_AP_SUPPLIERS']));
        $this->fails($client, 422, 'balance_validation_failed', 'PUT', $url, $rule('money:'.$foreignPayment->getMoneyAccount()->getId(), $accounts['ACC_MAIN_BANK']));
        $this->fails($client, 409, 'balance_conflict', 'POST', self::CASH.'/assignments', $this->assignment(0, 'operation', $foreignGoods, null, [(string) $foreignPayment->getId()], $accounts['ACC_AP_SUPPLIERS']));
        $this->fails($client, 422, 'balance_validation_failed', 'POST', self::CASH.'/assignments', $this->assignment(0, 'operation', $goods, null, [(string) $payment->getId()], $foreign['ACC_AP_SUPPLIERS']));
        self::assertSame([], $this->savedRules($company));
    }

    public function testEveryRouteNeedsManageAndWritesNeedCsrf(): void
    {
        [$client, $company] = $this->cashStarted();
        $id = Uuid::uuid7()->toString();
        $rule = [['key' => 'category:out:'.$id, 'accountId' => null]];
        $writes = [
            ['POST', '/assignments', $this->assignment(0, 'operation', null, null, [$id], $id)],
            ['PUT', '/rules', ['revision' => 0, 'changes' => $rule]],
            ['POST', '/automation', ['revision' => 0, 'enabled' => true]],
            ['POST', '/preset/preview', ['revision' => 0, 'changes' => $rule]],
            ['POST', '/preset/apply', ['revision' => 0, 'changes' => $rule, 'digest' => 'x']],
            ['POST', '/preset/undo', ['revision' => 0]],
            ['POST', '/reconciliation/transfer', ['date' => '2026-08-31', 'digest' => 'x']],
        ];
        foreach ($writes as [$method, $url, $body]) {
            $client->jsonRequest($method, self::CASH.$url, $body);
            self::assertResponseStatusCodeSame(403, $url.' без токена');
        }
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT cash_settings FROM balance_books WHERE company_id=?', [$company->getId()]));

        foreach (['', '/rules', '/operations/'.$id, '/reconciliation?date=2026-08-31'] as $url) {
            $writes[] = ['GET', $url, null];
        }
        // Право готовить и проводить документы настройку проводок не открывает.
        $this->loginGranted($client, $company, true, true);
        foreach ($writes as [$method, $url, $body]) {
            $this->api($client, $method, self::CASH.$url, $body);
            self::assertResponseStatusCodeSame(403, $method.' '.$url);
        }
        $this->loginMember($client, $company, AccessLevel::READ);
        $this->api($client, 'GET', self::CASH);
        self::assertResponseStatusCodeSame(403);
    }
}
