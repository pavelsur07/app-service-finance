import { isDate, monthStart, nextDay, previousDay } from '../common/dates';
import type { Report, ReportUrl } from './report.types';

export const NO_COMPARE = 'none';

/** Неверные даты остаются как есть: на них отвечает сервер. */
export function readUrl(search: string): ReportUrl {
    const params = new URLSearchParams(search);

    return { date: params.get('date') ?? '', compare: params.get('compare') ?? '', hideZero: params.get('zero') === 'hide' };
}

const query = (entries: Readonly<Record<string, string>>): string => {
    const text = new URLSearchParams(Object.entries(entries).filter(([, value]) => value !== '')).toString();

    return text === '' ? '' : `?${text}`;
};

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
    drafts: (date: string): string => `/balance/journal${query({ status: 'draft', to: date })}`,
};

/** Карточка статьи за период отчёта: со дня после даты сравнения, без неё — с начала месяца. */
export const articleUrl = (id: string, report: Pick<Report, 'date' | 'compare'>): string =>
    `/balance/articles/${encodeURIComponent(id)}/card${query({ from: report.compare === null ? monthStart(report.date) : nextDay(report.compare.date), to: report.date })}`;

export function reportTabs(date: string, compare: string): { statement: string; compare: string } | null {
    if (!isDate(date)) {
        return null;
    }
    const before = compare === '' || compare === NO_COMPARE ? previousDay(monthStart(date)) : compare;
    if (!isDate(before) || before >= date) {
        return null;
    }

    return {
        statement: query({ from: nextDay(before), to: date }),
        compare: query({ from: before, to: date }),
    };
}
