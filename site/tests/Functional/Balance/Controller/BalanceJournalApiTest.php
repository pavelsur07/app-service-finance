<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Balance\Enum\BalanceCategoryType;
use App\Company\Entity\Company;
use App\Company\Security\AccessLevel;
use App\Tests\Support\Balance\BalanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class BalanceJournalApiTest extends WebTestCaseBase
{
    use BalanceApi;

    private const string URL = '/api/balance/documents';

    public function testRowsShowAccountsAmountAndLinks(): void
    {
        [$client, $company, $ids] = $this->started();
        $posted = $this->save($client, 'operation', '2026-08-05', [[$ids['money'], 'increase', '10'], [$ids['equity'], 'increase', '10']], true);
        $reversal = $this->ok($client, 'POST', self::URL.'/'.$posted['id'].'/reverse', ['requestKey' => Uuid::uuid7()->toString(), 'date' => '2026-08-06', 'reason' => 'Ошибка']);

        $rows = $this->list($client)['items'];

        self::assertSame(['id', 'number', 'version', 'kind', 'status', 'date', 'reason', 'author', 'original', 'reversal', 'reversed', 'fromCash', 'cashSource', 'fromAccrual', 'accrualSource', 'accounts', 'lines', 'amount', 'uneven'], array_keys($rows[0]));
        self::assertSame([$reversal['id'], $posted['id']], [$rows[0]['id'], $rows[1]['id']]);
        self::assertSame([['id' => $posted['id'], 'number' => '2'], null, false], [$rows[0]['original'], $rows[0]['reversal'], $rows[0]['reversed']]);
        self::assertSame([null, ['id' => $reversal['id'], 'number' => '3'], true], [$rows[1]['original'], $rows[1]['reversal'], $rows[1]['reversed']]);
        self::assertSame([['name' => 'Деньги', 'direction' => 'increase'], ['name' => 'Капитал', 'direction' => 'increase']], $rows[1]['accounts']);
        self::assertSame([2, '1000', false, '2026-08-05', 'operation', 'posted'], [$rows[1]['lines'], $rows[1]['amount'], $rows[1]['uneven'], $rows[1]['date'], $rows[1]['kind'], $rows[1]['status']]);
        self::assertSame($company->getUser()?->getEmail(), $rows[1]['author']);
    }

    public function testAmountIsTheTurnover(): void
    {
        [$client, , $ids] = $this->started();
        self::assertSame(['1050', false, 2, 2], $this->amount($client, [[$ids['money'], 'decrease', '10.50'], [$ids['stock'], 'increase', '10.50']]), 'актив ↔ актив');
        self::assertSame(['1000', false, 2, 2], $this->amount($client, [[$ids['money'], 'decrease', '10'], [$ids['loan'], 'decrease', '10']]), 'актив ↔ пассив');
        self::assertSame(['700', false, 2, 2], $this->amount($client, [[$ids['loan'], 'increase', '7'], [$ids['equity'], 'decrease', '7']]), 'пассив ↔ пассив');
        self::assertSame(['21000', false, 3, 3], $this->amount($client, [[$ids['stock'], 'increase', '210'], [$ids['money'], 'decrease', '90'], [$ids['loan'], 'increase', '120']]), 'три строки');
        self::assertSame(['3000', false, 4, 3], $this->amount($client, [[$ids['stock'], 'increase', '30'], [$ids['money'], 'decrease', '10'], [$ids['loan'], 'increase', '10'], [$ids['equity'], 'increase', '10']]), 'четыре строки');
        self::assertSame([null, true, 2, 2], $this->amount($client, [[$ids['stock'], 'increase', '35'], [$ids['loan'], 'increase', '30']]), 'не сходится');
        self::assertSame([null, true, 1, 1], $this->amount($client, [[$ids['stock'], 'increase', '35']]), 'одна строка');
        self::assertSame([null, false, 0, 0], $this->amount($client, []), 'пустой');
    }

    public function testEveryFilterAndTabCounts(): void
    {
        [$client, $company, $ids] = $this->started();
        $pair = [[$ids['money'], 'increase', '10'], [$ids['equity'], 'increase', '10']];
        $this->save($client, 'operation', '2026-08-05', $pair, true, 'Скидка 100%_акция');
        $this->save($client, 'operation', '2026-08-06', $pair, false, 'Скидка 1000 рублей');
        $this->save($client, 'correction', '2026-08-07', [[$ids['stock'], 'increase', '1'], [$ids['loan'], 'increase', '1']], false, 'Письмо № 2 от поставщика');
        $cash = $this->save($client, 'operation', '2026-08-08', $pair, true, 'Оплата');
        $this->em()->getConnection()->executeStatement("UPDATE balance_operations SET request_key='cash:'||id||':x:post' WHERE id=?", [$cash['id']]);
        $owner = (string) $company->getUser()?->getId();

        $numbers = function (array $query) use ($client): array {
            $list = $this->list($client, $query);

            return [array_map('intval', array_column($list['items'], 'number')), array_values($list['counts'])];
        };

        self::assertSame([[5, 4, 3, 2, 1], [5, 2, 3]], $numbers([]));
        self::assertSame([[4, 3], [5, 2, 3]], $numbers(['status' => 'draft']));
        self::assertSame([[5, 2, 1], [5, 2, 3]], $numbers(['status' => 'posted']));
        self::assertSame([[4], [1, 1, 0]], $numbers(['kind' => 'correction']));
        self::assertSame([[5], [1, 0, 1]], $numbers(['source' => 'cash']));
        self::assertSame([[4, 3, 2, 1], [4, 2, 2]], $numbers(['source' => 'other']));
        self::assertSame([[4, 3], [2, 2, 0]], $numbers(['from' => '2026-08-06', 'to' => '2026-08-07']));
        self::assertSame([[4, 1], [2, 1, 1]], $numbers(['account_id' => $ids['loan']]));
        self::assertSame([[5, 4, 3, 2, 1], [5, 2, 3]], $numbers(['author_id' => $owner]));
        // Номер — и с «№»; в основании ищется введённое как есть, «%» и «_» — обычные символы.
        self::assertSame([[2], [1, 0, 1]], $numbers(['search' => '100%_']));
        self::assertSame([[4, 2], [2, 1, 1]], $numbers(['search' => '№ 2']));
        self::assertSame([[2], [1, 0, 1]], $numbers(['search' => '№2']));
        self::assertSame([[], [0, 0, 0]], $numbers(['search' => '\\']));
        self::assertSame([[3, 2], [2, 1, 1]], $numbers(['search' => 'скидка']));
        // Сочетание: вкладки считаются по остальным фильтрам.
        self::assertSame([[3], [2, 1, 1]], $numbers(['search' => 'скидка', 'status' => 'draft', 'kind' => 'operation', 'source' => 'other', 'from' => '2026-08-01', 'to' => '2026-08-31', 'account_id' => $ids['money'], 'author_id' => $owner]));
        // Пустые параметры прежней формы ничего не отбирают.
        self::assertSame([[5, 4, 3, 2, 1], [5, 2, 3]], $numbers(array_fill_keys(['search', 'status', 'kind', 'from', 'to', 'account_id', 'author_id'], '')));

        foreach ([['from' => '2026-02-30'], ['account_id' => 'x'], ['author_id' => 'x'], ['status' => 'x'], ['kind' => 'x'], ['source' => 'manual']] as $query) {
            $this->fails($client, 422, 'balance_validation_failed', 'GET', self::URL.'?'.http_build_query($query));
        }
    }

    public function testForeignIdsRevealNothing(): void
    {
        [$client, , $ids] = $this->started();
        $stranger = $this->login($client);
        $this->book($stranger);

        self::assertSame([], $this->list($client)['items']);
        self::assertSame(['all' => 0, 'draft' => 0, 'posted' => 0], $this->list($client, ['account_id' => $ids['money']])['counts']);
        self::assertSame([], $this->list($client, ['author_id' => Uuid::uuid7()->toString()])['items']);
    }

    public function testCashOperationIdIsForOwnerOnly(): void
    {
        [$client, $company, $ids] = $this->started();
        $document = $this->save($client, 'operation', '2026-08-05', [[$ids['money'], 'increase', '10'], [$ids['equity'], 'increase', '10']], true);
        $source = Uuid::uuid7()->toString();
        $this->em()->getConnection()->executeStatement('UPDATE balance_operations SET request_key=? WHERE id=?', ['cash:'.$source.':x:post', $document['id']]);

        $row = $this->list($client)['items'][0];
        self::assertSame([true, $source], [$row['fromCash'], $row['cashSource']]);

        $this->loginGranted($client, $company, prepare: true, post: true);
        $row = $this->list($client)['items'][0];
        self::assertSame([true, null], [$row['fromCash'], $row['cashSource']]);
        self::assertStringNotContainsString($source, (string) $client->getResponse()->getContent());
        $client->request('GET', '/balance/journal');
        self::assertStringNotContainsString($source, (string) $client->getResponse()->getContent());

        $this->loginMember($client, $company, AccessLevel::READ);
        self::assertCount(2, $this->list($client)['items']);
    }

    public function testFormerMemberIsNamedInRowsAndFilter(): void
    {
        [$client, $company] = $this->started();
        $former = Uuid::uuid7()->toString();
        $this->em()->getConnection()->executeStatement('UPDATE balance_operations SET author_id=? WHERE company_id=?', [$former, $company->getId()]);

        self::assertSame('Бывший участник', $this->list($client, ['author_id' => $former])['items'][0]['author']);
        $client->request('GET', '/balance/journal');
        $props = json_decode((string) $client->getCrawler()->filter('[data-island="balance-journal"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertContains(['id' => $former, 'label' => 'Бывший участник'], $props['authors']);
        self::assertCount(2, $props['authors']);
    }

    public function testPagesAndQueryCountDoNotDependOnRows(): void
    {
        [$client, , $ids] = $this->started();
        $lines = [[$ids['money'], 'increase', '1'], [$ids['equity'], 'increase', '1']];
        $this->save($client, 'operation', '2026-08-02', $lines);
        $few = $this->queries($client);
        for ($i = 0; $i < 50; ++$i) {
            $this->save($client, 'operation', '2026-08-03', $lines);
        }
        self::assertSame($few, $this->queries($client));

        $first = $this->list($client);
        self::assertSame([52, 1, 50, 50], [$first['total'], $first['page'], $first['perPage'], count($first['items'])]);
        foreach ([2, 3, 999] as $page) {
            $last = $this->list($client, ['page' => $page]);
            self::assertSame([2, ['2', '1']], [$last['page'], array_column($last['items'], 'number')], (string) $page);
        }
        self::assertSame(1, $this->list($client, ['page' => 5, 'status' => 'posted'])['page']);
    }

    /** @return array{KernelBrowser, Company, array{money: string, stock: string, equity: string, loan: string}} */
    private function started(): array
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company);
        $ids = [
            'money' => $this->account($company, $this->article($company, 'Деньги'), 'MONEY', 'Деньги', true),
            'stock' => $this->account($company, $this->article($company, 'Товары'), 'STOCK', 'Товары', true),
            'equity' => $this->account($company, $this->article($company, 'Капитал', BalanceCategoryType::PASSIVE), 'EQUITY', 'Капитал', true),
            'loan' => $this->account($company, $this->article($company, 'Кредиты', BalanceCategoryType::PASSIVE), 'LOAN', 'Кредиты', true),
        ];
        $this->save($client, 'opening', '2026-08-01', [[$ids['money'], 'increase', '100'], [$ids['loan'], 'increase', '100']], true, 'Начальные остатки');

        return [$client, $company, $ids];
    }

    /**
     * @param list<array{string, string, string}> $lines
     *
     * @return array<string, mixed>
     */
    private function save(KernelBrowser $client, string $kind, string $date, array $lines, bool $post = false, string $reason = 'Проверка'): array
    {
        $saved = $this->ok($client, 'POST', self::URL, [
            'requestKey' => Uuid::uuid7()->toString(), 'kind' => $kind, 'date' => $date, 'reason' => $reason, 'version' => null, 'post' => $post, 'confirmZero' => false,
            'lines' => array_map(static fn (array $line): array => ['accountId' => $line[0], 'direction' => $line[1], 'amount' => $line[2]], $lines),
        ]);
        self::assertSame([$post ? 'posted' : 'draft', null], [$saved['status'], $saved['error']]);

        return $saved;
    }

    /**
     * Черновик с такими строками в списке: сумма, «не сходится», число строк и показанных счетов.
     *
     * @param list<array{string, string, string}> $lines
     *
     * @return array{string|null, bool, int, int}
     */
    private function amount(KernelBrowser $client, array $lines): array
    {
        $id = $this->save($client, 'operation', '2026-08-05', $lines)['id'];
        $row = array_column($this->list($client)['items'], null, 'id')[$id];

        return [$row['amount'], $row['uneven'], $row['lines'], count($row['accounts'])];
    }

    /**
     * @param array<string, string|int> $query
     *
     * @return array<string, mixed>
     */
    private function list(KernelBrowser $client, array $query = []): array
    {
        return $this->ok($client, 'GET', self::URL.'?'.http_build_query($query));
    }

    private function queries(KernelBrowser $client): int
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $client->disableReboot();
        $holder->reset();
        $this->list($client);

        return array_sum(array_map(count(...), $holder->getData()));
    }
}
