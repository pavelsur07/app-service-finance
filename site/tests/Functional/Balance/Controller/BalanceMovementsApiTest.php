<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Company\Entity\Company;
use App\Company\Security\AccessLevel;
use App\Tests\Support\Balance\BalanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class BalanceMovementsApiTest extends WebTestCaseBase
{
    use BalanceApi;

    private const string URL = '/api/balance/movements';

    public function testEveryNumberEqualsTheStatement(): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $second = $this->account($company, $this->articleOf($asset), 'SECOND', 'Касса');
        $group = $this->groupOf($company, 'Оборотные активы', $this->articleOf($asset));
        $this->postBalance($client, 'operation', '2026-09-10', [[$asset, 'increase', '10.01'], [$passive, 'increase', '10.01']]);
        $this->postBalance($client, 'operation', '2026-09-11', [[$asset, 'decrease', '4'], [$second, 'increase', '4']]);

        $view = $this->ok($client, 'GET', self::URL.'?from=2026-09-01&to=2026-09-30');
        $statement = self::getContainer()->get(LedgerQuery::class)->statement((string) $company->getId(), '2026-09-01', '2026-09-30');

        self::assertSame(['2026-09-01', '2026-09-30', '2026-09-01', 'RUB', 2, true, '2026-08-01', true, true], [$view['from'], $view['to'], $view['effectiveFrom'], $view['currency'], $view['digits'], $view['initialized'], $view['startDate'], $view['started'], $view['canManage']]);
        self::assertSame((new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d'), $view['today']);
        self::assertSame([$statement['asset'], $statement['passive'], $statement['difference']], [$view['asset']['closing'], $view['passive']['closing'], $view['difference']]);
        $rows = array_column($view['rows'], null, 'id');
        foreach ($statement['accounts'] as $account) {
            self::assertSame(['opening' => $account['opening'], 'increase' => $account['increase'], 'decrease' => $account['decrease'], 'closing' => $account['closing']], $rows[$account['id']]['amounts'], (string) $account['name']);
        }
        // Перевод внутри группы виден и в увеличении, и в уменьшении.
        self::assertSame(['opening' => '10000', 'increase' => '1401', 'decrease' => '400', 'closing' => '11001'], $rows[$group]['amounts']);
        self::assertSame($rows[$group]['amounts'], $view['asset']);
        // Группа, затем её счета по названию.
        self::assertSame([[$group, 'group', null], [$second, 'account', $group], [$asset, 'account', $group]], array_map(static fn (array $row): array => [$row['id'], $row['kind'], $row['parentId']], array_slice($view['rows'], (int) array_search($group, array_column($view['rows'], 'id'), true), 3)));
        self::assertSame(['Деньги', null], [$rows[$asset]['articleName'], $rows[$group]['articleName']]);
        self::assertSame(['id', 'kind', 'parentId', 'name', 'type', 'articleName', 'archived', 'amounts'], array_keys($view['rows'][0]));
    }

    public function testClosingEqualsTheBalanceReport(): void
    {
        [$client, , $asset, $passive] = $this->started();
        $this->postBalance($client, 'operation', '2026-09-10', [[$asset, 'decrease', '3'], [$passive, 'decrease', '3']]);
        $view = $this->ok($client, 'GET', self::URL.'?from=2026-09-01&to=2026-09-30');
        $report = $this->ok($client, 'GET', '/api/balance/report?date=2026-09-30');
        self::assertSame([$report['asset'], $report['passive'], $report['difference']], [$view['asset']['closing'], $view['passive']['closing'], $view['difference']]);
    }

    public function testHiddenGroupLiftsItsContentAndHiddenArticleKeepsAccounts(): void
    {
        [$client, $company, $asset] = $this->started();
        $db = $this->em()->getConnection();
        $hidden = $this->groupOf($company, 'Денежные средства', $this->articleOf($asset));
        $root = $this->groupOf($company, 'Оборотные активы', $hidden);
        $empty = $this->groupOf($company, 'Пустая группа');
        $db->executeStatement('UPDATE balance_articles SET is_visible=false WHERE id IN (?,?)', [$hidden, $this->articleOf($asset)]);
        $db->executeStatement('UPDATE balance_accounts SET is_archived=true WHERE id=?', [$asset]);

        $view = $this->ok($client, 'GET', self::URL.'?from=2026-08-01&to=2026-08-31');
        $rows = array_column($view['rows'], null, 'id');
        self::assertArrayNotHasKey($hidden, $rows);
        self::assertArrayNotHasKey($empty, $rows);
        self::assertSame([$root, true, '10000'], [$rows[$asset]['parentId'], $rows[$asset]['archived'], $rows[$root]['amounts']['closing']]);

        // Скрыт корень: счёт остаётся в корне стороны, итог прежний.
        $db->executeStatement('UPDATE balance_articles SET is_visible=false WHERE id=?', [$root]);
        $view = $this->ok($client, 'GET', self::URL.'?from=2026-08-01&to=2026-08-31');
        self::assertNull(array_column($view['rows'], 'parentId', 'id')[$asset]);
        self::assertSame('10000', $view['asset']['closing']);
    }

    public function testMismatchIsReturnedToTheKopeck(): void
    {
        [$client, $company, $asset] = $this->started();
        $this->em()->getConnection()->executeStatement('UPDATE balance_operation_lines SET amount=amount+40 WHERE company_id=? AND account_id=?', [$company->getId(), $asset]);
        $view = $this->ok($client, 'GET', self::URL.'?from=2026-08-01&to=2026-08-31');
        self::assertSame(['10040', '10000', '40'], [$view['asset']['closing'], $view['passive']['closing'], $view['difference']]);
    }

    public function testPeriodAcrossAndBeforeTheAccountingStart(): void
    {
        [$client] = $this->started();
        $view = $this->ok($client, 'GET', self::URL.'?from=2026-07-01&to=2026-08-31');
        self::assertSame([true, '2026-08-01', '10000', '0'], [$view['started'], $view['effectiveFrom'], $view['asset']['opening'], $view['asset']['increase']]);

        $view = $this->ok($client, 'GET', self::URL.'?from=2026-06-01&to=2026-07-31');
        self::assertSame([true, false, null, '2026-08-01', [], '0'], [$view['initialized'], $view['started'], $view['effectiveFrom'], $view['startDate'], $view['rows'], $view['asset']['closing']]);
    }

    public function testNotStartedBook(): void
    {
        $client = static::createClient();
        $this->login($client);
        $view = $this->ok($client, 'GET', self::URL);
        self::assertSame([null, false, null, false, []], [$view['currency'], $view['initialized'], $view['startDate'], $view['started'], $view['rows']]);
    }

    public function testDefaultPeriodIsCurrentMonthAndBadPeriodsAreRefused(): void
    {
        [$client] = $this->started();
        $view = $this->ok($client, 'GET', self::URL);
        self::assertSame([substr($view['today'], 0, 8).'01', $view['today']], [$view['from'], $view['to']]);
        foreach (['?from=2026-02-30&to=2026-03-01', '?from=2026-09-02&to=2026-09-01', '?from=вчера', '?to='] as $query) {
            self::assertNotSame('', $this->fails($client, 422, 'balance_validation_failed', 'GET', self::URL.$query)['message']);
        }
        // Старая ссылка с будущей датой открывается.
        self::assertTrue($this->ok($client, 'GET', self::URL.'?from=2026-08-01&to=2099-01-01')['started']);
    }

    public function testCurrencyWithoutKopecksAndDrafts(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company, 'JPY');
        [$asset, $passive] = $this->pair($company);
        $this->postBalance($client, 'opening', '2026-08-01', [[$asset, 'increase', '1500'], [$passive, 'increase', '1500']]);
        foreach (['2026-07-31', '2026-08-31', '2026-09-01'] as $date) {
            $this->ok($client, 'POST', '/api/balance/documents', $this->balanceDocument('operation', $date, [], false));
        }
        $view = $this->ok($client, 'GET', self::URL.'?from=2026-08-01&to=2026-08-31');
        self::assertSame(['JPY', 0, '1500', 2], [$view['currency'], $view['digits'], $view['asset']['closing'], $view['drafts']]);
        self::assertSame($this->ok($client, 'GET', '/api/balance/report?date=2026-08-31')['drafts'], $view['drafts']);
    }

    public function testForeignCompanyAndReader(): void
    {
        [$client, $company, $asset] = $this->started();
        $this->loginMember($client, $company, AccessLevel::READ);
        $view = $this->ok($client, 'GET', self::URL.'?from=2026-08-01&to=2026-08-31');
        self::assertSame([false, '10000'], [$view['canManage'], $view['asset']['closing']]);

        $this->login($client);
        $view = $this->ok($client, 'GET', self::URL.'?from=2026-08-01&to=2026-08-31');
        self::assertNotContains($asset, array_column($view['rows'], 'id'));
        self::assertSame('0', $view['asset']['closing']);
    }

    /** @return array{KernelBrowser, Company, string, string} */
    private function started(): array
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company);
        [$asset, $passive] = $this->pair($company);
        $this->postBalance($client, 'opening', '2026-08-01', [[$asset, 'increase', '100'], [$passive, 'increase', '100']]);

        return [$client, $company, $asset, $passive];
    }
}
