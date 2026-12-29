import type { AutoRuleRunFilter } from './operationsPages.api';
import type { Option } from './types';

export interface RestoredSelection {
    filter: AutoRuleRunFilter;
    /** Что из прежней выборки больше недоступно: «счета — 1». */
    lost: string[];
    /** Списки, из которых пропало всё выбранное: пустой список означает «все». */
    widened: ('accounts' | 'rules')[];
}

/** Прежняя выборка для «Изменить выборку»: счёт могли удалить, правило — отключить. */
export function restoreSelection(initial: AutoRuleRunFilter, accounts: readonly Option[], rules: readonly Option[]): RestoredSelection {
    const result: RestoredSelection = { filter: { ...initial }, lost: [], widened: [] };
    for (const [key, options, label] of [['accounts', accounts, 'счета'], ['rules', rules, 'правила']] as const) {
        const kept = initial[key].filter((id) => options.some((option) => option.id === id));
        result.filter[key] = kept;
        if (kept.length < initial[key].length) {
            result.lost.push(`${label} — ${initial[key].length - kept.length}`);
            if (kept.length === 0) {
                result.widened.push(key);
            }
        }
    }

    return result;
}
