<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Balance\Enum\BalanceCategoryType;
use App\Company\Entity\Company;
use App\Tests\Support\Balance\BalanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class BalanceCardApiTest extends WebTestCaseBase
{
    use BalanceApi;

    private const string PERIOD = 'from=2026-09-01&to=2026-09-30';

    public function testBarEqualsMovementsAndFreshMovesComeFirst(): void
    {
        [$client, , $asset, $passive] = $this->started();
        $this->postBalance($client, 'operation', '2026-08-20', [[$asset, 'increase', '1'], [$passive, 'increase', '1']]);
        $first = $this->postBalance($client, 'operation', '2026-09-10', [[$asset, 'increase', '10.01'], [$passive, 'increase', '10.01']], 'Взнос');
        $second = $this->postBalance($client, 'operation', '2026-09-10', [[$asset, 'decrease', '4'], [$passive, 'decrease', '4']]);
        $third = $this->postBalance($client, 'operation', '2026-09-05', [[$asset, 'increase', '2'], [$passive, 'increase', '2']]);

        $card = $this->card($client, $asset);
        self::assertSame(['opening' => '10100', 'increase' => '1201', 'decrease' => '400', 'closing' => '10901'], $card['amounts']);
        $movements = $this->ok($client, 'GET', '/api/balance/movements?'.self::PERIOD);
        self::assertSame(array_column($movements['rows'], 'amounts', 'id')[$asset], $card['amounts']);
        self::assertSame([[$second, '-400', '10901'], [$first, '1001', '11301'], [$third, '200', '10300']], $this->moves($card));
        self::assertSame(['id', 'documentId', 'number', 'kind', 'date', 'reason', 'original', 'fromCash', 'fromAccrual', 'account', 'counterparts', 'moreCounterparts', 'change', 'balance'], array_keys($card['rows'][0]));
        self::assertSame(['operation', '2026-09-10', 'Взнос', null, false, ['Внесенный капитал'], 0], [$card['rows'][1]['kind'], $card['rows'][1]['date'], $card['rows'][1]['reason'], $card['rows'][1]['original'], $card['rows'][1]['fromCash'], $card['rows'][1]['counterparts'], $card['rows'][1]['moreCounterparts']]);
        self::assertSame([3, ['all' => 3, 'increase' => 2, 'decrease' => 1], 3, '801'], [$card['moves'], $card['counts'], $card['total'], $card['found']]);
    }

    public function testBalanceAfterIgnoresPagesAndFilters(): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $goods = $this->account($company, $this->article($company, 'Товары'), 'GOODS', 'Склад 100%_скидка');
        for ($day = 1; $day <= 60; ++$day) {
            $date = (new \DateTimeImmutable('2026-08-31'))->modify('+'.intdiv($day, 3).' day')->format('Y-m-d');
            0 === $day % 3
                ? $this->postBalance($client, 'operation', $date, [[$asset, 'decrease', '0.05'], [$goods, 'increase', '0.05']], 'Закупка')
                : $this->postBalance($client, 'operation', $date, [[$asset, 'increase', '1'], [$passive, 'increase', '1']], 'Взнос');
        }
        $url = '/api/balance/accounts/'.$asset.'/card?from=2026-08-01&to=2026-09-30';
        [$page1, $page2] = [$this->ok($client, 'GET', $url), $this->ok($client, 'GET', $url.'&page=2')];
        self::assertSame([50, 10, 60, 50, 2], [\count($page1['rows']), \count($page2['rows']), $page2['total'], $page2['perPage'], $page2['page']]);
        self::assertSame($page1['amounts'], $page2['amounts']);
        $all = array_column([...$page1['rows'], ...$page2['rows']], 'balance', 'id');
        self::assertCount(60, $all);
        // Каждый остаток — предыдущий плюс изменение; первый идёт от остатка на начало.
        $running = $page1['amounts']['opening'];
        foreach (array_reverse([...$page1['rows'], ...$page2['rows']]) as $row) {
            $running = bcadd($running, $row['change'], 0);
            self::assertSame($running, $row['balance']);
        }
        self::assertSame($page1['amounts']['closing'], $running);
        self::assertSame($page2['rows'], $this->ok($client, 'GET', $url.'&page=99')['rows']);

        foreach (['direction=decrease' => [20, '-100'], 'direction=increase' => [40, '4000'], 'search=закуп' => [20, '-100'], 'search='.rawurlencode('100%_') => [20, '-100'], 'search='.rawurlencode('№ 5') => [1, '100'], 'search=нет' => [0, '0'], 'search=%25' => [20, '-100']] as $filter => [$total, $found]) {
            $card = $this->ok($client, 'GET', $url.'&'.$filter);
            self::assertSame([$total, $found, 60], [$card['total'], $card['found'], $card['moves']], $filter);
            self::assertSame($page1['amounts'], $card['amounts'], $filter);
            foreach ($card['rows'] as $row) {
                self::assertSame($all[$row['id']], $row['balance'], $filter);
            }
        }
        // Счётчики вкладок — по остальным фильтрам.
        $card = $this->ok($client, 'GET', $url.'&direction=increase&search=Закупка');
        self::assertSame([['all' => 20, 'increase' => 0, 'decrease' => 20], 0, 1], [$card['counts'], $card['total'], $card['page']]);
        $this->fails($client, 422, 'balance_validation_failed', 'GET', $url.'&direction=up');
    }

    public function testTransferInsideArticleShowsBothLinesWithOneBalance(): void
    {
        [$client, $company, $asset] = $this->started();
        $second = $this->account($company, $this->articleOf($asset), 'SECOND', 'Накопительный');
        $transfer = $this->postBalance($client, 'operation', '2026-09-10', [[$asset, 'decrease', '30'], [$second, 'increase', '30']]);

        $card = $this->card($client, $this->articleOf($asset), 'articles');
        self::assertSame(['opening' => '10000', 'increase' => '3000', 'decrease' => '3000', 'closing' => '10000'], $card['amounts']);
        self::assertSame([$transfer, $transfer], array_column($card['rows'], 'documentId'));
        self::assertSame(['10000', '10000'], array_column($card['rows'], 'balance'));
        self::assertEqualsCanonicalizing([['Основной счет', ['Накопительный'], '-3000'], ['Накопительный', ['Основной счет'], '3000']], array_map(static fn (array $row): array => [$row['account'], $row['counterparts'], $row['change']], $card['rows']));
        self::assertSame([['Накопительный', '3000'], ['Основной счет', '7000']], array_map(static fn (array $row): array => [$row['name'], $row['amounts']['closing']], $card['accounts']));

        $one = $this->card($client, $this->articleOf($asset), 'articles', '&account_id='.$second);
        self::assertSame([1, '3000', '10000', 2], [$one['total'], $one['found'], $one['rows'][0]['balance'], $one['moves']]);
    }

    public function testCounterpartsAreTheOppositeSide(): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $goods = $this->account($company, $this->article($company, 'Товары'), 'GOODS', 'Склад');
        [$loan, $fee, $tax] = array_map(fn (string $name): string => $this->account($company, $this->article($company, $name, BalanceCategoryType::PASSIVE), $name, $name), ['Кредит', 'Комиссия', 'Налог']);
        $this->postBalance($client, 'operation', '2026-09-01', [[$asset, 'increase', '100'], [$loan, 'increase', '60'], [$fee, 'increase', '20'], [$tax, 'increase', '20']]);
        // Две строки слева и одна справа: сосед по своей стороне не показывается.
        $this->postBalance($client, 'operation', '2026-09-02', [[$asset, 'increase', '10'], [$goods, 'increase', '5'], [$passive, 'increase', '15']]);
        $this->postBalance($client, 'operation', '2026-09-03', [[$passive, 'decrease', '1'], [$loan, 'increase', '1']]);

        $rows = $this->card($client, $asset)['rows'];
        self::assertSame([['Внесенный капитал'], 0], [$rows[0]['counterparts'], $rows[0]['moreCounterparts']]);
        self::assertSame([2, 1], [\count($rows[1]['counterparts']), $rows[1]['moreCounterparts']]);
        self::assertSame([], array_diff($rows[1]['counterparts'], ['Кредит', 'Комиссия', 'Налог']));

        $rows = $this->card($client, $passive)['rows'];
        self::assertSame(['Кредит'], $rows[0]['counterparts']);
        self::assertEqualsCanonicalizing(['Основной счет', 'Склад'], $rows[1]['counterparts']);
        self::assertSame(1, $this->card($client, $asset, 'accounts', '&search=налог')['total']);
        self::assertSame(0, $this->card($client, $asset, 'accounts', '&search=склад')['total']);
    }

    public function testReversalAndCashOrigin(): void
    {
        [$client, , $asset, $passive] = $this->started();
        $id = $this->postBalance($client, 'operation', '2026-09-10', [[$asset, 'increase', '5'], [$passive, 'increase', '5']]);
        $this->ok($client, 'POST', '/api/balance/documents/'.$id.'/reverse', ['requestKey' => Uuid::uuid7()->toString(), 'date' => '2026-09-12', 'reason' => 'Ошибка']);
        $this->em()->getConnection()->executeStatement("UPDATE balance_operations SET request_key='cash:'||id WHERE id=?", [$id]);

        $rows = $this->card($client, $asset)['rows'];
        self::assertSame(['reversal', ['id' => $id, 'number' => '2'], false, '-500', '10000'], [$rows[0]['kind'], $rows[0]['original'], $rows[0]['fromCash'], $rows[0]['change'], $rows[0]['balance']]);
        self::assertSame(['operation', null, true, '10500'], [$rows[1]['kind'], $rows[1]['original'], $rows[1]['fromCash'], $rows[1]['balance']]);
    }

    public function testGroupIncludesNestedArticlesInTreeOrder(): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $goods = $this->account($company, $this->article($company, 'Аванс'), 'GOODS', 'Авансы');
        $inner = $this->groupOf($company, 'Деньги и счета', $this->articleOf($asset));
        $root = $this->groupOf($company, 'Оборотные', $inner, $this->articleOf($goods));
        $db = $this->em()->getConnection();
        $db->executeStatement('UPDATE balance_articles SET sort_order=1 WHERE id=?', [$inner]);
        $db->executeStatement('UPDATE balance_articles SET sort_order=2 WHERE id=?', [$this->articleOf($goods)]);
        $this->postBalance($client, 'operation', '2026-09-10', [[$goods, 'increase', '7'], [$passive, 'increase', '7']]);

        $card = $this->card($client, $root, 'articles');
        self::assertSame(['Основной счет', 'Авансы'], array_column($card['accounts'], 'name'));
        self::assertSame(['10000', '10700', 1], [$card['amounts']['opening'], $card['amounts']['closing'], $card['moves']]);
        self::assertSame($this->ok($client, 'GET', '/api/balance/movements?'.self::PERIOD)['asset'], $card['amounts']);
        // Пустая группа — не ошибка.
        self::assertSame([[], 0, '0'], array_values(array_intersect_key($this->card($client, $this->groupOf($company, 'Пустая'), 'articles'), ['accounts' => 1, 'moves' => 1, 'found' => 1])));
    }

    public function testPeriodBeforeTheAccountingStart(): void
    {
        [$client, , $asset] = $this->started();
        $card = $this->ok($client, 'GET', '/api/balance/accounts/'.$asset.'/card?from=2026-06-01&to=2026-07-31');
        self::assertSame([false, null, [], 0], [$card['started'], $card['effectiveFrom'], $card['rows'], $card['moves']]);
        $card = $this->ok($client, 'GET', '/api/balance/accounts/'.$asset.'/card?from=2026-06-01&to=2026-08-31');
        self::assertSame([true, '2026-08-01', '10000', 0], [$card['started'], $card['effectiveFrom'], $card['amounts']['opening'], $card['moves']]);
        $this->fails($client, 422, 'balance_validation_failed', 'GET', '/api/balance/accounts/'.$asset.'/card?from=2026-09-02&to=2026-09-01');
    }

    public function testForeignAndMalformedIdsAreNotFound(): void
    {
        [$client, $company, $asset] = $this->started();
        $foreign = $this->newCompany();
        [$foreignAccount] = $this->pair($foreign);
        $article = $this->articleOf($asset);
        foreach (['accounts/'.$foreignAccount, 'articles/'.$this->articleOf($foreignAccount), 'accounts/'.$article, 'accounts/не-uuid', 'articles/'.Uuid::uuid7()] as $path) {
            $this->api($client, 'GET', '/api/balance/'.$path.'/card');
            self::assertResponseStatusCodeSame(404, $path);
        }
        // Заглавные буквы в UUID — та же запись, а не карточка с нулями.
        self::assertSame('10000', $this->card($client, strtoupper($asset))['amounts']['closing']);
        self::assertSame('10000', $this->card($client, strtoupper($article), 'articles')['amounts']['closing']);
        $other = $this->account($company, $this->article($company, 'Товары'), 'GOODS', 'Склад');
        foreach ([$foreignAccount, $other, 'не-uuid'] as $id) {
            $this->api($client, 'GET', '/api/balance/articles/'.$article.'/card?account_id='.$id);
            self::assertResponseStatusCodeSame(404, $id);
        }
    }

    public function testQueryCountDoesNotDependOnRows(): void
    {
        [$client, , $asset, $passive] = $this->started();
        $count = function () use ($client, $asset): int {
            $client->enableProfiler();
            $this->card($client, $asset);
            $collector = $client->getProfile() ? $client->getProfile()->getCollector('db') : null;
            self::assertInstanceOf(DoctrineDataCollector::class, $collector);

            return $collector->getQueryCount();
        };
        $this->postBalance($client, 'operation', '2026-09-01', [[$asset, 'increase', '1'], [$passive, 'increase', '1']]);
        $one = $count();
        for ($i = 0; $i < 12; ++$i) {
            $this->postBalance($client, 'operation', '2026-09-02', [[$asset, 'increase', '1'], [$passive, 'increase', '1']]);
        }
        self::assertSame($one, $count());
    }

    /** @return array<string, mixed> */
    private function card(KernelBrowser $client, string $id, string $kind = 'accounts', string $filters = ''): array
    {
        return $this->ok($client, 'GET', '/api/balance/'.$kind.'/'.$id.'/card?'.self::PERIOD.$filters);
    }

    /**
     * @param array<string, mixed> $card
     *
     * @return list<array{string, string, string}> документ, изменение, остаток после
     */
    private function moves(array $card): array
    {
        return array_map(static fn (array $row): array => [(string) $row['documentId'], (string) $row['change'], (string) $row['balance']], array_values($card['rows']));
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
