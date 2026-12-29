import React, { useMemo, useState } from 'react';
import type { TagSummaryRow } from './unitExtended.types';
import SppAmount from './SppAmount';
import { sortTagSummary } from './tagSummarySort';
import type { TagSummarySortDirection, TagSummarySortField } from './tagSummarySort';
import { formatMoney, formatQty } from '@/react/shared/format/number';
import { SortHeader } from '@/react/shared/ui/SortHeader';

interface TagSummaryTableProps {
    rows: TagSummaryRow[];
    isLoading: boolean;
}

const HEADERS: { field: TagSummarySortField; label: string; tooltip?: string }[] = [
    { field: 'name', label: 'Тег' },
    { field: 'listingsCount', label: 'Листингов' },
    { field: 'revenue', label: 'Выручка' },
    { field: 'quantity', label: 'Кол-во' },
    { field: 'averageCheckRub', label: 'Сред. чек', tooltip: 'Средний чек: (выручка − возвраты) / (продано − возвращено, шт.)' },
    { field: 'revenueWithSpp', label: 'Выручка с СПП', tooltip: 'Продажи − возвраты по цене с СПП' },
    { field: 'vat', label: 'НДС', tooltip: 'Начисленный НДС до исключения самовыкупов, без вычетов' },
    { field: 'costPriceTotal', label: 'Себест.' },
    { field: 'stockCapitalRub', label: 'Капитал.', tooltip: 'Остаток на МП FBO/FBS/RFBS (капитализация остатка)' },
    { field: 'adSpend', label: 'Реклама' },
    { field: 'buyoutQty', label: 'Самовыкупы, шт.' },
    { field: 'buyoutExpense', label: 'Расходы на самовыкупы' },
    { field: 'promotion', label: 'Продвижение всего' },
    { field: 'totalCosts', label: 'Итого затрат' },
    { field: 'profit', label: 'Прибыль', tooltip: 'После НДС' },
    { field: 'marginPercent', label: 'Маржа %' },
];

function formatPercent(value: number | null): string {
    return value === null ? '—' : `${value.toFixed(1)}%`;
}

function marginColor(value: number | null): string {
    if (value === null) return '';
    if (value < 5) return 'text-red';
    if (value <= 15) return 'text-yellow';
    return 'text-green';
}

const TagSummaryTable: React.FC<TagSummaryTableProps> = ({ rows, isLoading }) => {
    const [sortField, setSortField] = useState<TagSummarySortField>('revenue');
    const [sortDirection, setSortDirection] = useState<TagSummarySortDirection>('desc');
    const management = rows[0]?.buyoutQty !== undefined;
    const headers = management ? HEADERS : HEADERS.filter(({ field }) => !['buyoutQty', 'buyoutExpense', 'promotion'].includes(field));
    const sortedRows = useMemo(
        () => sortTagSummary(rows, sortField, sortDirection),
        [rows, sortField, sortDirection],
    );

    const handleSort = (field: TagSummarySortField) => {
        if (field === sortField) {
            setSortDirection((previous) => previous === 'asc' ? 'desc' : 'asc');
        } else {
            setSortField(field);
            setSortDirection('desc');
        }
    };

    // Прежние строки не показываем: они от прошлого отбора.
    if (isLoading) {
        return (
            <div className="card-body text-center text-muted py-4">
                <span className="spinner-border spinner-border-sm me-2" role="status" />
                Загрузка…
            </div>
        );
    }

    if (rows.length === 0) {
        return (
            <div className="card-body text-muted py-4">
                Нет данных за выбранный период.
            </div>
        );
    }

    return (
        <>
            <div className="card-body py-2 text-muted small border-bottom">
                Листинг с несколькими тегами учтён в каждом теге — сумма по тегам может превышать итог.
            </div>
            <div className="table-responsive">
                <table className="table card-table table-vcenter">
                    <thead>
                        <tr>
                            {headers.map((header) => (
                                <SortHeader
                                    key={header.field}
                                    active={sortField === header.field}
                                    dir={sortDirection}
                                    className={header.field === 'name' ? undefined : 'text-end'}
                                    title={header.tooltip}
                                    onSort={() => handleSort(header.field)}
                                >
                                    {header.label}
                                </SortHeader>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {sortedRows.map((row) => (
                            <tr key={row.tagId ?? '__untagged__'}>
                                <td>
                                    {row.tagId === null
                                        ? <span className="text-muted">{row.name}</span>
                                        : <span className="tag-chip">{row.name}</span>}
                                </td>
                                <td className="text-end">{row.listingsCount.toLocaleString('ru-RU')}</td>
                                <td className="text-end">{formatMoney(row.revenue)}</td>
                                <td className="text-end">{row.quantity.toLocaleString('ru-RU')}</td>
                                <td className="text-end">{formatMoney(row.averageCheckRub)}</td>
                                <td className="text-end"><SppAmount value={row.revenueWithSpp} missingRows={row.sppMissingRows} /></td>
                                <td className="text-end"><SppAmount value={row.vat} missingRows={row.vatMissingRows} /></td>
                                <td className="text-end">{formatMoney(row.costPriceTotal)}</td>
                                <td className="text-end">
                                    {formatMoney(row.stockCapitalRub)}
                                    {row.stockCapitalUnknownCount > 0 && (
                                        <span
                                            className="text-muted ms-1"
                                            title={`Сумма неполная: у ${row.stockCapitalUnknownCount} из ${row.listingsCount} листингов стоимость остатка неизвестна (не загружен остаток либо неизвестна себестоимость единицы) и в сумму не вошла`}
                                        >
                                            *
                                        </span>
                                    )}
                                </td>
                                <td className="text-end">{formatMoney(row.adSpend)}</td>
                                {management && (
                                    <>
                                        <td className="text-end">{formatQty(row.buyoutQty)}</td>
                                        <td className="text-end">{formatMoney(row.buyoutExpense, 2)}</td>
                                        <td className="text-end">{formatMoney(row.promotion, 2)}</td>
                                    </>
                                )}
                                <td className="text-end">{formatMoney(row.totalCosts)}</td>
                                <td className="text-end">{formatMoney(row.profit)}</td>
                                <td className={`text-end ${marginColor(row.marginPercent)}`}>
                                    {formatPercent(row.marginPercent)}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </>
    );
};

export default TagSummaryTable;
