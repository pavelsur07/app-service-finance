<?php

declare(strict_types=1);

namespace App\Balance\Infrastructure\Query;

use App\Balance\Api\Response\BalanceReportCompare;
use App\Balance\Api\Response\BalanceReportRow;
use App\Balance\Api\Response\BalanceReportSync;
use App\Balance\Api\Response\BalanceReportView;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Domain\Policy\ReportCompareDate;
use App\Balance\DTO\BalanceRowView;
use App\Balance\ReadModel\BalanceReport;
use Doctrine\DBAL\Connection;
use Symfony\Component\Intl\Currencies;

/** Экран «Баланс»: отчёт на дату, дата сравнения и неучтённые черновики — одним снимком БД. */
final readonly class ReportPageQuery
{
    public function __construct(private LedgerQuery $ledger, private BalanceReportQuery $reports, private Connection $db)
    {
    }

    /**
     * @param string $compare дата, `none` или пустая строка — по умолчанию
     * @param array{manage: bool, prepare: bool, ...} $permissions
     * @param \Closure(): BalanceReportSync $sync вызывается, только если учёт на дату вёлся и есть право `manage`
     */
    public function view(string $companyId, string $date, string $compare, array $permissions, \Closure $sync): BalanceReportView
    {
        $day = LedgerAmount::date($date);
        [$book, $initialized, $report, $compareDate, $before, $drafts, $state] = $this->ledger->snapshot(function () use ($companyId, $day, $date, $compare, $permissions, $sync): array {
            $book = $this->ledger->book($companyId);
            $initialized = null !== $book && (bool) $book['initialized'];
            $compareDate = ReportCompareDate::resolve($date, $compare, $initialized ? (string) $book['start_date'] : null);

            $report = $this->reports->buildForCompanyAndDate($companyId, $day);

            return [
                $book,
                $initialized,
                $report,
                $compareDate,
                null === $compareDate ? null : $this->reports->buildForCompanyAndDate($companyId, LedgerAmount::date($compareDate)),
                (int) $this->db->fetchOne("SELECT COUNT(*) FROM balance_operations WHERE company_id=? AND status='draft' AND operation_date<=?", [$companyId, $date]),
                // В том же снимке: иначе проводка между чтениями дала бы «обработано» при прежних остатках.
                $report->isInitialized() && $permissions['manage'] ? $sync() : null,
            ];
        });
        $started = $report->isInitialized();
        $was = null !== $before && $before->isInitialized() ? $before : null;

        return new BalanceReportView(
            (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d'),
            $date,
            $report->getCurrency(),
            null === $report->getCurrency() ? 2 : Currencies::getFractionDigits($report->getCurrency()),
            $initialized,
            isset($book['start_date']) ? (string) $book['start_date'] : null,
            $started,
            ['manage' => $permissions['manage'], 'prepare' => $permissions['prepare']],
            $report->getAssetMinor(),
            $report->getPassiveMinor(),
            $report->getDifferenceMinor(),
            null === $compareDate ? null : new BalanceReportCompare($compareDate, null !== $was, $was?->getAssetMinor(), $was?->getPassiveMinor()),
            $drafts,
            $state,
            $started ? self::rows($report, $was) : [],
        );
    }

    /** @return list<BalanceReportRow> */
    private static function rows(BalanceReport $report, ?BalanceReport $was): array
    {
        $before = [];
        foreach (null === $was ? [] : self::flatten($was->getRoots(), null, true) as [$row]) {
            $before[$row->id] = $row->amountMinor;
        }

        return array_map(
            static fn (array $item): BalanceReportRow => new BalanceReportRow($item[0]->id, $item[1], $item[0]->name, $item[0]->type, $item[0]->amountMinor, null === $was ? null : $before[$item[0]->id] ?? '0'),
            self::flatten($report->getRoots(), null, false),
        );
    }

    /**
     * Обход дерева. Скрытая статья не выводится, её вложенные остаются на её месте; суммы групп её учитывают.
     *
     * @param list<BalanceRowView> $rows
     *
     * @return list<array{BalanceRowView, string|null}> статья и её видимый родитель
     */
    private static function flatten(array $rows, ?string $parentId, bool $withHidden): array
    {
        $result = [];
        foreach ($rows as $row) {
            $shown = $withHidden || $row->isVisible;
            if ($shown) {
                $result[] = [$row, $parentId];
            }
            array_push($result, ...self::flatten($row->children, $shown ? $row->id : $parentId, $withHidden));
        }

        return $result;
    }
}
