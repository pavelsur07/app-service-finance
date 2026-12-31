import { formatDateRu } from '@/react/shared/period/periodPresets';
import type { BankAccount, MoneyAccount, Package } from './connection.types';

/** «2026-12-26T09:43:00+03:00» → «26.12.2026 09:43»: время сервера, без пересчёта в пояс браузера. */
export function dateTimeRu(value: string | null): string {
    return value === null ? '—' : `${formatDateRu(value.slice(0, 10))} ${value.slice(11, 16)}`;
}

export interface LinkOption {
    id: string;
    label: string;
}

/**
 * Что можно выбрать для банковского счёта: денежные счета той же валюты. Привязанный, но уже
 * недоступный остаётся первым пунктом; счёту, которого в 1С больше нет, привязку можно только снять.
 */
export function linkOptions(bank: BankAccount, accounts: readonly MoneyAccount[]): LinkOption[] {
    const linked = bank.money_account_id;
    const options = accounts
        .filter(({ id, currency }) => currency === bank.currency && (bank.present || id === linked))
        .map(({ id, name, number }) => ({
            id,
            label: [name, number].filter(Boolean).join(' ') + (number === bank.number ? ' · номер совпадает' : ''),
        }));

    return linked === null || options.some(({ id }) => id === linked) ? options : [{ id: linked, label: 'Привязанный счёт недоступен' }, ...options];
}

/** Выбор в списке; если выбранный счёт из него пропал — текущая привязка, а не прежний id. */
export function currentChoice(selected: string, linked: string, options: readonly LinkOption[]): string {
    return selected === '' || options.some(({ id }) => id === selected) ? selected : linked;
}

export interface PackageOutcome {
    text: string;
    failed: boolean;
    /** null — пакет ещё не обработан или упал целиком. */
    errors: number | null;
}

export function packageOutcome({ kind, state, error, result }: Package): PackageOutcome {
    if (state === 'failed') {
        return { text: error ?? 'Не удалось обработать пакет.', failed: true, errors: null };
    }
    if (result === null) {
        return { text: state === 'receiving' ? 'Ждём остальные части' : 'Результата обработки пока нет', failed: false, errors: null };
    }

    return {
        text: kind === 'invoices'
            ? `Загружено ${result.applied}, отменено ${result.cancelled}`
            : `Создано ${result.created}, повторов ${result.duplicates}, пропущено ${result.skipped}, без привязки ${result.unlinked}`
                + (result.updated === undefined ? '' : `, обновлено ${result.updated}, отменено ${result.deactivated ?? 0}, восстановлено ${result.restored ?? 0}, устарело ${result.stale ?? 0}, конфликтов ${result.conflicts ?? 0}, отсутствует ${result.missing ?? 0}`),
        failed: false,
        errors: result.errors + (kind === 'invoices' ? 0 : result.unlinked + (result.missing ?? 0)),
    };
}
