import type { CashState, ReconciledAccount, Reconciliation } from './cash.types';

export const differs = (row: ReconciledAccount): boolean => row.difference !== '0';

/** Счета, на которые надо смотреть: разница, другой остаток на начало или не введённый поздний остаток; остальные свёрнуты. */
export function splitAccounts({ accounts }: Pick<Reconciliation, 'accounts'>): [ReconciledAccount[], ReconciledAccount[]] {
    const bad = (row: ReconciledAccount): boolean => differs(row) || row.opening !== row.initial || !row.entered;

    return [accounts.filter(bad), accounts.filter((row) => !bad(row))];
}

/** Почему передать нельзя; null — можно. Условия те же, что проверит сервер. */
export function transferBlock({ openingOk, manual }: Pick<Reconciliation, 'openingOk' | 'manual'>, state: Pick<CashState, 'enabled' | 'mine'> | null): string | null {
    if (!openingOk) {
        return 'Сначала сверьте остатки на начало учёта.';
    }
    if (manual) {
        return 'Сначала разберите ручные движения по денежным счетам.';
    }
    if (state === null || (state.enabled && state.mine)) {
        return null;
    }

    return state.enabled ? 'Проведение включил другой пользователь. Чтобы передать операции, включите его от своего имени.' : 'Сначала включите автопроведение.';
}
