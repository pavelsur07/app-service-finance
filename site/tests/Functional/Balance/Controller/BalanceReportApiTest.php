<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Balance\Application\SyncOverview;
use App\Balance\DTO\BalanceRowView;
use App\Balance\Enum\BalanceCategoryType;
use App\Balance\Infrastructure\Query\BalanceReportQuery;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Tests\Builders\Balance\BalanceOperationBuilder;
use App\Tests\Builders\Balance\BalanceOperationLineBuilder;
use App\Tests\Builders\MoySklad\MoySkladConnectionBuilder;
use App\Tests\Support\Balance\BalanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class BalanceReportApiTest extends WebTestCaseBase
{
    use BalanceApi;

    private const string URL = '/api/balance/report';

    public function testAmountsEqualTheLedgerOnBothDates(): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $this->post($client, 'operation', '2026-09-10', [[$asset, 'increase', '10.01'], [$passive, 'increase', '10.01']]);
        $this->post($client, 'operation', '2026-10-05', [[$asset, 'decrease', '3'], [$passive, 'decrease', '3']]);

        $report = $this->ok($client, 'GET', self::URL.'?date=2026-10-31');

        self::assertSame(['2026-10-31', 'RUB', 2, true, '2026-08-01', true], [$report['date'], $report['currency'], $report['digits'], $report['initialized'], $report['startDate'], $report['started']]);
        self::assertSame((new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d'), $report['today']);
        self::assertSame(['10701', '10701', '0'], [$report['asset'], $report['passive'], $report['difference']]);
        self::assertSame(['date' => '2026-09-30', 'started' => true, 'asset' => '11001', 'passive' => '11001'], $report['compare']);
        self::assertSame($this->expected($company, '2026-10-31'), array_column($report['rows'], 'amount', 'id'));
        self::assertSame($this->expected($company, '2026-09-30'), array_column($report['rows'], 'compareAmount', 'id'));
        self::assertSame(['id', 'parentId', 'name', 'type', 'amount', 'compareAmount'], array_keys($report['rows'][0]));
    }

    public function testCompareDateIsChosenDisabledOrRefused(): void
    {
        [$client] = $this->started();
        $compare = fn (string $query): ?array => $this->ok($client, 'GET', self::URL.$query)['compare'];

        // В августе прошлый месяц ещё до начала учёта: по умолчанию сравнивать не с чем.
        self::assertNull($compare('?date=2026-08-15'));
        self::assertNull($compare('?date=2026-10-31&compare=none'));
        self::assertSame('2026-08-31', $compare('?date=2026-10-31&compare=2026-08-31')['date'] ?? null);

        $report = $this->ok($client, 'GET', self::URL.'?date=2026-10-31&compare=2026-07-01');
        self::assertSame(['date' => '2026-07-01', 'started' => false, 'asset' => null, 'passive' => null], $report['compare']);
        self::assertSame([null], array_values(array_unique(array_column($report['rows'], 'compareAmount'))));

        foreach (['?date=2026-02-30', '?date=', '?date=2026-10-31&compare=2026-10-31', '?date=2026-10-31&compare=2026-11-01', '?date=2026-10-31&compare=вчера'] as $query) {
            $this->fails($client, 422, 'balance_validation_failed', 'GET', self::URL.$query);
        }
        // Старая ссылка с будущей датой открывается.
        self::assertTrue($this->ok($client, 'GET', self::URL.'?date=2099-01-01')['started']);
    }

    public function testHiddenArticleGivesItsPlaceToChildren(): void
    {
        [$client, $company, $asset] = $this->started();
        $db = $this->em()->getConnection();
        $child = (string) $db->fetchOne('SELECT article_id FROM balance_accounts WHERE id=?', [$asset]);
        [$root, $hidden] = [$this->article($company, 'Оборотные активы'), $this->article($company, 'Денежные средства')];
        $db->executeStatement("UPDATE balance_articles SET kind='group' WHERE id IN (?,?)", [$root, $hidden]);
        $db->executeStatement('UPDATE balance_articles SET parent_id=?,level=2,is_visible=false WHERE id=?', [$root, $hidden]);
        $db->executeStatement('UPDATE balance_articles SET parent_id=?,level=3 WHERE id=?', [$hidden, $child]);

        $report = $this->ok($client, 'GET', self::URL.'?date=2026-08-31');
        $rows = array_column($report['rows'], null, 'id');

        self::assertArrayNotHasKey($hidden, $rows);
        self::assertSame([$root, '10000'], [$rows[$child]['parentId'], $rows[$child]['amount']]);
        self::assertSame('10000', $rows[$root]['amount']);

        // Скрыт корень: вложенная статья становится корневой, итог стороны прежний.
        $db->executeStatement('UPDATE balance_articles SET is_visible=false WHERE id=?', [$root]);
        $report = $this->ok($client, 'GET', self::URL.'?date=2026-08-31');
        self::assertNull(array_column($report['rows'], 'parentId', 'id')[$child]);
        self::assertSame('10000', $report['asset']);
    }

    public function testMismatchIsReturnedToTheKopeck(): void
    {
        [$client, $company, $asset] = $this->started();
        $this->em()->getConnection()->executeStatement('UPDATE balance_operation_lines SET amount = amount + 40 WHERE company_id = ? AND account_id = ?', [$company->getId(), $asset]);

        $report = $this->ok($client, 'GET', self::URL.'?date=2026-08-31');

        self::assertSame(['10040', '10000', '40'], [$report['asset'], $report['passive'], $report['difference']]);
    }

    public function testNotStartedAndEarlyDatesHaveNoZeroReport(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $report = $this->ok($client, 'GET', self::URL);
        self::assertSame([null, false, null, false, [], null, null], [$report['currency'], $report['initialized'], $report['startDate'], $report['started'], $report['rows'], $report['compare'], $report['sync']]);

        // Первое открытие раздела создаёт книгу без даты начала.
        $client->request('GET', '/balance/');
        self::assertResponseIsSuccessful();
        self::assertNull($this->ok($client, 'GET', self::URL)['startDate']);
        $this->em()->getConnection()->executeStatement('DELETE FROM balance_books WHERE company_id=?', [$company->getId()]);

        $this->book($company);
        [$asset, $passive] = $this->pair($company);
        $report = $this->ok($client, 'GET', self::URL);
        self::assertSame(['RUB', false, '2026-08-01', []], [$report['currency'], $report['initialized'], $report['startDate'], $report['rows']]);

        $this->post($client, 'opening', '2026-08-01', [[$asset, 'increase', '100'], [$passive, 'increase', '100']]);
        $report = $this->ok($client, 'GET', self::URL.'?date=2026-07-31');
        self::assertSame([true, false, [], null], [$report['initialized'], $report['started'], $report['rows'], $report['sync']]);
    }

    public function testCurrencyWithoutKopecks(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company, 'JPY');
        [$asset, $passive] = $this->pair($company);
        $this->post($client, 'opening', '2026-08-01', [[$asset, 'increase', '1500'], [$passive, 'increase', '1500']]);

        $report = $this->ok($client, 'GET', self::URL.'?date=2026-08-31');

        self::assertSame(['JPY', 0, '1500'], [$report['currency'], $report['digits'], $report['asset']]);
    }

    public function testDraftsUpToTheDateAreCounted(): void
    {
        [$client, $company] = $this->started();
        foreach (['2026-08-10', '2026-08-31', '2026-09-01'] as $date) {
            $this->ok($client, 'POST', '/api/balance/documents', $this->body('operation', $date, [], false));
        }
        $foreign = $this->newCompany();
        $this->operation($foreign, '2026-08-10');

        self::assertSame(2, $this->ok($client, 'GET', self::URL.'?date=2026-08-31')['drafts']);
        self::assertSame(0, $this->ok($client, 'GET', self::URL.'?date=2026-08-09')['drafts']);
        self::assertSame(4, $this->total($company));
    }

    public function testSyncIsForOwnerOnly(): void
    {
        [$client, $company] = $this->started();
        self::assertSame(['connected' => false, 'pending' => 0, 'issues' => 0, 'oldSnapshots' => 0, 'oldSnapshotDate' => null], array_slice($this->ok($client, 'GET', self::URL)['sync'], 0, 5));

        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE balance_books SET cash_settings=jsonb_build_object('owner', ?::text) WHERE company_id=?", [(string) $company->getUser()?->getId(), $company->getId()]);
        $db->insert('balance_cash_sources', ['company_id' => $company->getId(), 'source_id' => Uuid::uuid7()->toString(), 'failure' => 'Нет связи с денежным счетом.']);
        $sync = $this->ok($client, 'GET', self::URL)['sync'];
        self::assertSame([true, 1], [$sync['connected'], $sync['issues']]);
        self::assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $sync['checked']);
        // Ни текстов ошибок, ни id операций отчёт не отдаёт.
        self::assertSame(['connected', 'pending', 'issues', 'oldSnapshots', 'oldSnapshotDate', 'checked'], array_keys($sync));

        $this->loginMember($client, $company, AccessLevel::WRITE);
        $report = $this->ok($client, 'GET', self::URL);
        self::assertNull($report['sync']);
        self::assertSame(['manage' => false, 'prepare' => false], $report['permissions']);
    }

    public function testStoresNeedMarketplaceRight(): void
    {
        [$client, $company, , $passive] = $this->started();
        $companyId = (string) $company->getId();
        $connection = MoySkladConnectionBuilder::aConnection()->withCompanyId($companyId)->build();
        $this->em()->persist($connection);
        $this->em()->flush();
        $this->em()->getConnection()->insert('moysklad_store_balance_settings', ['company_id' => $companyId, 'connection_id' => $connection->getId(), 'actor_user_id' => $company->getUser()?->getId(),
            'counter_account_id' => $passive, 'enabled' => 'true', 'updated_at' => '2026-08-01 00:00:00']);

        // Склад без настроенной связи — «требует внимания»; у владельца право на маркетплейсы есть.
        $sync = $this->ok($client, 'GET', self::URL)['sync'];
        self::assertSame([true, 1], [$sync['connected'], $sync['issues']]);

        $overview = self::getContainer()->get(SyncOverview::class);
        self::assertSame(1, $overview->forDate($companyId, '2026-08-31', true)['issues']);
        $hidden = $overview->forDate($companyId, '2026-08-31', false);
        self::assertSame([false, 0, []], [$hidden['connected'], $hidden['issues'], $hidden['stores']]);
    }

    public function testForeignCompanyAndMemberWithoutFinance(): void
    {
        [$client, $company] = $this->started();
        $foreign = $this->login($client);
        self::assertSame([[], '0'], [$this->ok($client, 'GET', self::URL)['rows'], $this->ok($client, 'GET', self::URL)['asset']]);
        self::assertNotSame($company->getId(), $foreign->getId());

        $company = $this->em()->find(Company::class, $company->getId());
        self::assertInstanceOf(Company::class, $company);
        $member = \App\Tests\Builders\Company\UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Маркетплейсы', [Module::MARKETPLACE->value => AccessLevel::READ->value], $company);
        $this->em()->persist($member);
        $this->em()->persist($role);
        $this->em()->persist(\App\Tests\Builders\Company\CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($company)->withUser($member)->withAccessRole($role)->build());
        $this->em()->flush();
        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $this->fails($client, 403, 'access_denied', 'GET', self::URL);
    }

    /** @return array{KernelBrowser, Company, string, string} */
    private function started(): array
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company);
        [$asset, $passive] = $this->pair($company);
        $this->post($client, 'opening', '2026-08-01', [[$asset, 'increase', '100'], [$passive, 'increase', '100']]);

        return [$client, $company, $asset, $passive];
    }

    /** @param list<array{string, string, string}> $lines */
    private function post(KernelBrowser $client, string $kind, string $date, array $lines): void
    {
        self::assertSame('posted', $this->ok($client, 'POST', '/api/balance/documents', $this->body($kind, $date, $lines, true))['status']);
    }

    /**
     * @param list<array{string, string, string}> $lines
     *
     * @return array<string, mixed>
     */
    private function body(string $kind, string $date, array $lines, bool $post): array
    {
        return [
            'requestKey' => Uuid::uuid7()->toString(), 'kind' => $kind, 'date' => $date, 'reason' => 'Проверка', 'version' => null, 'post' => $post, 'confirmZero' => false,
            'lines' => array_map(static fn (array $line): array => ['accountId' => $line[0], 'direction' => $line[1], 'amount' => $line[2]], $lines),
        ];
    }

    /** @return array<string, string> остатки статей по прежнему запросу отчёта */
    private function expected(Company $company, string $date): array
    {
        $flat = static function (array $rows) use (&$flat): array {
            $result = [];
            foreach ($rows as $row) {
                self::assertInstanceOf(BalanceRowView::class, $row);
                $result += [$row->id => $row->amountMinor] + $flat($row->children);
            }

            return $result;
        };

        return $flat(self::getContainer()->get(BalanceReportQuery::class)->buildForCompanyAndDate((string) $company->getId(), new \DateTimeImmutable($date))->getRoots());
    }

    private function operation(Company $company, string $date): void
    {
        $account = $this->account($company, $this->article($company, 'Чужая', BalanceCategoryType::ASSET), 'F', 'Чужой');
        $operation = BalanceOperationBuilder::aBalanceOperation()->withCompanyId((string) $company->getId())->build();
        $this->em()->persist($operation);
        $this->em()->persist(BalanceOperationLineBuilder::aBalanceOperationLine()->withCompanyId((string) $company->getId())->withOperationId($operation->getId())->withAccountId($account)->build());
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement('UPDATE balance_operations SET operation_date=? WHERE id=?', [$date, $operation->getId()]);
    }

    private function total(Company $company): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id=?', [$company->getId()]);
    }
}
