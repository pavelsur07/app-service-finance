import { previousDay } from '../common/dates';
import type { Period } from '../common/periods';
import { query } from '../common/query';
import type { MovementsUrl } from './movements.types';

export const MOVEMENTS_PAGE = '/balance/statement';

/** Неверные даты остаются как есть: на них отвечает сервер. */
export function readUrl(search: string): MovementsUrl {
    const params = new URLSearchParams(search);

    return { from: params.get('from') ?? '', to: params.get('to') ?? '', q: params.get('q') ?? '', all: params.get('all') === '1' };
}

export const toSearch = ({ from, to, q, all }: MovementsUrl): string => query({ from, to, q, all: all ? '1' : '' });

export const movementsUrl = ({ from, to }: MovementsUrl): string => `/api/balance/movements${query({ from, to })}`;

/** Вкладка «Баланс»: остаток на конец периода против конца дня перед его началом. */
export const reportTab = ({ from, to }: Period): string => query({ date: to, compare: previousDay(from) });
