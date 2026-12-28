import React from 'react';
import type { BuyoutColumns } from './unitExtended.types';
import { formatMoney, formatQty } from '@/react/shared/format/number';
import { cn } from '@/react/shared/lib/cn';
import styles from './UnitExtendedTable.module.css';

interface BuyoutColumn {
    field: keyof BuyoutColumns;
    label: string;
    tooltip: string;
}

/** Группы шапки: название группы не повторяется в колонках, полное имя — в подсказке. */
export const BUYOUT_GROUPS: { label: string; columns: BuyoutColumn[] }[] = [
    {
        label: 'Самовыкупы',
        columns: [
            { field: 'buyoutQty', label: 'Кол-во', tooltip: 'Самовыкупы, шт. — исключены из количества продаж' },
            { field: 'buyoutShare', label: 'Доля %', tooltip: 'Доля самовыкупов: самовыкупы / (продажи + самовыкупы), шт.' },
            { field: 'buyoutRevenue', label: 'Выручка', tooltip: 'Выручка самовыкупов — исключена из выручки товара' },
            { field: 'buyoutCostPrice', label: 'Себест.', tooltip: 'Возврат себестоимости по самовыкупам — уже вычтен из себестоимости' },
            { field: 'buyoutCommission', label: 'Комиссия', tooltip: 'Комиссия самовыкупов — входит в расходы на самовыкупы' },
            { field: 'buyoutLogistics', label: 'Логистика', tooltip: 'Логистика самовыкупов, включая последнюю милю, — входит в расходы на самовыкупы' },
            { field: 'buyoutFee', label: 'Вознагр.', tooltip: 'Вознаграждение за самовыкупы' },
            { field: 'buyoutLoss', label: 'Потери', tooltip: 'Потеря товара при самовыкупах' },
            { field: 'buyoutExpense', label: 'Расходы', tooltip: 'Расходы на самовыкупы: оплата за товар − выручка + комиссия + логистика + эквайринг + НДС + вознаграждение + потеря товара' },
            { field: 'buyoutGoodsReturn', label: 'Возврат тов.', tooltip: 'Из расходов — выкупы ради возврата своего товара: в продвижение и ДРР не входят' },
            { field: 'buyoutUnit', label: 'Расход ед.', tooltip: 'Стоимость самовыкупа: расходы на самовыкупы / самовыкупы, шт.' },
        ],
    },
    {
        label: 'Продвижение',
        columns: [
            { field: 'promotion', label: 'Всего', tooltip: 'Продвижение всего: реклама + расходы на самовыкупы без возврата товара' },
            { field: 'promotionDrr', label: 'ДРР общ. %', tooltip: 'Общий ДРР: продвижение / выручка до возвратов без самовыкупов' },
        ],
    },
];

/** Заголовок состава расходов; выкупы ради возврата товара отделены от продвижения. */
export function buyoutBreakdownTitle({ buyoutExpense = 0, buyoutGoodsReturn = 0 }: BuyoutColumns): string {
    const title = 'Состав расходов на самовыкупы';

    return buyoutGoodsReturn === 0 ? title : `${title}: продвижение — ${formatMoney(buyoutExpense - buyoutGoodsReturn, 2)}, возврат товара — ${formatMoney(buyoutGoodsReturn, 2)}`;
}

export function buyoutCells(row?: BuyoutColumns, details?: { isExpanded: boolean; onToggle: () => void }): React.ReactNode {
    return BUYOUT_GROUPS.flatMap(({ columns }) => columns.map(({ field }, index) => {
        const value = row?.[field];
        const className = cn('text-end', index === 0 && styles.groupStart);
        let text = '—';
        let exact: string | undefined;
        if (value != null) {
            if (field === 'buyoutQty') text = formatQty(value);
            else if (field === 'buyoutShare' || field === 'promotionDrr') text = value.toLocaleString('ru-RU') + '%';
            else {
                text = formatMoney(value);
                exact = formatMoney(value, 2);
            }
        }
        if (field === 'buyoutExpense' && details && row?.buyoutQty) {
            return (
                <td key={field} className={className}>
                    <button
                        type="button"
                        className={`btn btn-sm ${details.isExpanded ? 'btn-primary' : 'btn-ghost-primary'} p-1`}
                        onClick={details.onToggle}
                        title={`${exact} — показать состав расходов на самовыкупы`}
                        aria-expanded={details.isExpanded}
                    >
                        {text}
                        <i className={`ti ti-chevron-${details.isExpanded ? 'up' : 'down'} ms-1`} aria-hidden="true" />
                    </button>
                </td>
            );
        }
        return <td key={field} className={className} title={exact}>{text}</td>;
    }));
}
