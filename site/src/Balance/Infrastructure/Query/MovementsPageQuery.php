<?php

declare(strict_types=1);

namespace App\Balance\Infrastructure\Query;

use App\Balance\Api\Response\BalanceMovementsRow;
use App\Balance\Api\Response\BalanceMovementsView;
use App\Balance\Api\Response\BalanceTurnover;
use App\Balance\Application\CashPostingSettings;
use App\Balance\Infrastructure\Http\LedgerPeriod;
use Symfony\Component\Intl\Currencies;

/** Экран «Движения»: ведомость `LedgerQuery::statement()`, разложенная по видимым группам баланса. */
final readonly class MovementsPageQuery
{
    public function __construct(private LedgerQuery $ledger)
    {
    }

    public function view(string $companyId, LedgerPeriod $period, bool $canManage): BalanceMovementsView
    {
        return $this->ledger->snapshot(function () use ($companyId, $period, $canManage): BalanceMovementsView {
            $book = $this->ledger->book($companyId);
            $statement = $this->ledger->statement($companyId, $period->from, $period->to);
            $started = (bool) $statement['accounting_started'];
            /** @var list<array<string, mixed>> $accounts */
            $accounts = $started ? $statement['accounts'] : [];
            $side = static fn (string $type): BalanceTurnover => BalanceTurnover::sum(array_values(array_filter($accounts, static fn (array $row): bool => $row['type'] === $type)));
            $currency = $book['currency'] ?? null;

            return new BalanceMovementsView(
                CashPostingSettings::today(),
                $period->from,
                $period->to,
                $statement['effective_from'],
                $currency,
                null === $currency ? 2 : Currencies::getFractionDigits($currency),
                (bool) ($book['initialized'] ?? false),
                $book['start_date'] ?? null,
                $started,
                $canManage,
                $side('asset'),
                $side('passive'),
                $started ? (string) $statement['difference'] : '0',
                $this->ledger->draftsThrough($companyId, $period->to),
                $started ? self::rows($this->ledger->categories($companyId), $accounts) : [],
            );
        });
    }

    /**
     * Группы без счетов не выводятся. Скрытая группа отдаёт своё содержимое ближайшей видимой;
     * счета скрытой статьи остаются.
     *
     * @param list<array<string, mixed>> $articles обход дерева: родитель раньше вложенных
     * @param list<array<string, mixed>> $accounts
     *
     * @return list<BalanceMovementsRow>
     */
    private static function rows(array $articles, array $accounts): array
    {
        $byArticle = [];
        foreach ($accounts as $account) {
            $byArticle[(string) $account['article_id']][] = $account;
        }
        $parents = array_column($articles, 'parent_id', 'id');
        /** @var array<string, list<array<string, mixed>>> $inside счета группы вместе с вложенными */
        $inside = [];
        foreach ($byArticle as $articleId => $list) {
            for ($id = (string) $articleId; '' !== $id; $id = (string) ($parents[$id] ?? '')) {
                $inside[$id] = [...($inside[$id] ?? []), ...$list];
            }
        }
        $rows = [];
        /** @var array<string, string|null> $anchor видимая группа, под которой стоит содержимое статьи */
        $anchor = [];
        foreach ($articles as $article) {
            $id = (string) $article['id'];
            $parentId = null === $article['parent_id'] ? null : ($anchor[(string) $article['parent_id']] ?? null);
            $anchor[$id] = $parentId;
            if ('group' === $article['kind'] && $article['is_visible'] && isset($inside[$id])) {
                $rows[] = new BalanceMovementsRow($id, 'group', $parentId, (string) $article['name'], (string) $article['type'], null, (bool) $article['is_archived'], BalanceTurnover::sum($inside[$id]));
                $anchor[$id] = $id;
            }
            foreach ($byArticle[$id] ?? [] as $account) {
                $rows[] = new BalanceMovementsRow((string) $account['id'], 'account', $anchor[$id], (string) $account['name'], (string) $account['type'], (string) $article['name'], (bool) $account['is_archived'], BalanceTurnover::sum([$account]));
            }
        }

        return $rows;
    }
}
