import { formatDecimal } from '@/react/shared/format/amount';
import type { PlReportRow } from './pl-report.types';

const DECIMALS: Readonly<Record<PlReportRow['format'], number>> = { MONEY: 2, QTY: 2, RATIO: 4, PERCENT: 1 };

export interface Cell {
    /** Модуль числа: отрицательные в отчёте — в скобках, а не с минусом. */
    abs: string;
    negative: boolean;
    /** Видимый текст целиком, он же подсказка ячейки. */
    text: string;
}

/** Строка `ValueFormatter` («-1 234.50», «12.5 %») → ячейка; `null` — значения нет. */
export function parseCell(raw: string | undefined, format: PlReportRow['format']): Cell | null {
    if (raw === undefined || raw === '—') {
        return null;
    }
    const number = raw.replace(/[\s%]/g, '');
    const negative = number.startsWith('-');
    const abs = negative ? number.slice(1) : number;
    const plain = formatDecimal(abs, DECIMALS[format]) + (format === 'PERCENT' ? ' %' : '');

    return { abs, negative, text: negative ? `(${plain})` : plain };
}
