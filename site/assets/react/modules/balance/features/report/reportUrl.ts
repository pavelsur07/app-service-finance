import { isDate, monthStart, nextDay } from '../common/dates';
import { cardUrl } from '../common/periods';
import { query } from '../common/query';
import type { Report, ReportUrl } from './report.types';

export const NO_COMPARE = 'none';

/** Неверные даты остаются как есть: на них отвечает сервер. */
export function readUrl(search: string): ReportUrl {
    const params = new URLSearchParams(search);

    return { date: params.get('date') ?? '', compare: params.get('compare') ?? '', hideZero: params.get('zero') === 'hide' };
}

export const toSearch = ({ date, compare, hideZero }: ReportUrl): string => query({ date, compare, zero: hideZero ? 'hide' : '' });

export const reportUrl = ({ date, compare }: ReportUrl): string => `/api/balance/report${query({ date, compare })}`;

/** Новая дата отчёта; своя дата сравнения остаётся, только если она раньше. */
export const withDate = (url: ReportUrl, date: string): ReportUrl => ({ ...url, date, compare: url.compare === NO_COMPARE || url.compare < date ? url.compare : '' });

/** Страницы раздела. */
export const ROUTES = {
    index: '/balance/',
    setup: '/balance/setup',
    opening: '/balance/documents/new',
    cash: (date: string): string => `/balance/cash${query({ through: date })}`,
    sync: (date: string): string => `/balance/sync${query({ date })}`,
};

/** Карточка статьи за период отчёта: со дня после даты сравнения, без неё — с начала месяца. */
export const articleUrl = (id: string, report: Pick<Report, 'date' | 'compare'>): string =>
    cardUrl('articles', id, { from: report.compare === null ? monthStart(report.date) : nextDay(report.compare.date), to: report.date });

/** Параметры вкладки «Движения»: со дня после даты сравнения, без неё — с начала месяца. null — дат ещё нет. */
export function movementsTab(date: string, compare: string): string | null {
    if (!isDate(date)) {
        return null;
    }
    const from = compare === '' || compare === NO_COMPARE ? monthStart(date) : isDate(compare) ? nextDay(compare) : '';

    return from === '' || from > date ? null : query({ from, to: date });
}
