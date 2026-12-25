import { formatDecimal } from '@/react/shared/format/amount';
import type { DealAdjustment, DealCard } from './dealCard.types';

export const TABS = ['items', 'charges', 'adjustments'] as const;
export type Tab = (typeof TABS)[number];

/** Вкладка из адреса: те же значения `tab`, что у прежней страницы. */
export function readTab(search: string): Tab {
    const value = new URLSearchParams(search).get('tab');

    return TABS.find((tab) => tab === value) ?? 'items';
}

export function toSearch(tab: Tab): string {
    return tab === 'items' ? '' : `?tab=${tab}`;
}

export interface Abilities {
    /** Шапка, позиции, расходы и подтверждение. */
    edit: boolean;
    /** Корректировки и отмена сделки. */
    open: boolean;
}

/** Что примет сервер (DealManager): кнопок, которые закончатся отказом, на экране нет. */
export function abilities(status: DealCard['status'], canWrite: boolean): Abilities {
    return { edit: canWrite && status === 'draft', open: canWrite && (status === 'draft' || status === 'confirmed') };
}

/** «1 234,5» → «1234.5»: сервер принимает точку и цифры без пробелов. */
export function toDecimal(value: string): string {
    return value.replace(/\s/g, '').replace(',', '.');
}

/** «1500.00» → «1500», «0.50» → «0,5»: значение для поля правки. */
export function fromDecimal(value: string): string {
    return (value.includes('.') ? value.replace(/\.?0+$/, '') : value).replace('.', ',');
}

/** Количество без нулевых копеек: «2», «0,5». */
export function formatQty(value: string): string {
    return formatDecimal(value, 2).replace(/,00$/, '').replace(/(,\d)0$/, '$1');
}

/** Возврат и скидка уменьшают сумму сделки (DealTotalsCalculator), хранятся без знака. */
export function reducesAmount(type: DealAdjustment['type']): boolean {
    return type === 'return' || type === 'discount';
}

/** Сегодня в часовом поясе браузера, `YYYY-MM-DD`. */
export function today(now: Date = new Date()): string {
    const pad = (n: number): string => String(n).padStart(2, '0');

    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}
