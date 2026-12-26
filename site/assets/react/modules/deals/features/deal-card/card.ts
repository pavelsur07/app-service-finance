import { ApiError } from '@/api/client';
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

export type Direction = '' | 'increase' | 'decrease';

/**
 * Что мешает отправить корректировку: направление «Исправления» выбирают явно, а минус в поле с ним спорил бы.
 * Остальное проверяет сервер.
 */
export function adjustmentErrors(type: string, direction: Direction, input: string): Record<string, string> {
    if (type !== 'correction') {
        return {};
    }

    return {
        ...(direction === '' ? { direction: 'Выберите, увеличить или уменьшить сумму.' } : {}),
        ...(/^\s*[-−]/.test(input) ? { amount: 'Введите сумму без минуса: направление выбирается выше.' } : {}),
    };
}

/** Сумма корректировки для сервера: знак есть только у исправления. */
export function adjustmentAmount(type: string, direction: Direction, input: string): string {
    const value = toDecimal(input);

    return type === 'correction' && direction === 'decrease' && value !== '' ? `-${value}` : value;
}

/** Возврат и скидка уменьшают сумму сделки (DealTotalsCalculator), хранятся без знака. */
export function reducesAmount(type: DealAdjustment['type']): boolean {
    return type === 'return' || type === 'discount';
}

/**
 * Карточку пора перечитать: ответ потерян и запись могла пройти, либо сделку изменили в другом окне.
 * Ошибка в полях ничего не меняет, но и не отменяет прежнего сбоя в том же окне (`before`).
 */
export function mayHaveChanged(error: unknown, before = false): boolean {
    return before || !(error instanceof ApiError) || error.fields === undefined;
}

export function pricingFields(mode: string, rate: string, cost: string): { vatMode: string | null; vatRate: number | null; plannedCost: string | null } {
    return {
        vatMode: mode || null,
        vatRate: (mode === 'extra' || mode === 'included') && rate !== '' ? Number(rate) : null,
        plannedCost: toDecimal(cost) || null,
    };
}
