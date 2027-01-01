import type { AccrualRule, AccrualView, CashAccount, RuleFilter } from './cash.types';
import type { RuleEdits } from './rulesModel';
import { valueOf } from './rulesModel';

const normal = (text: string): string => text.toLowerCase().replaceAll('ё', 'е');

/** Отбор строк; изменённая видна всегда: её проверяют и видят её ошибку. */
export function visibleAccruals(rules: readonly AccrualRule[], accounts: readonly CashAccount[], edits: RuleEdits, filter: RuleFilter, search: string): AccrualRule[] {
    const names = new Map(accounts.map(({ id, name }) => [id, name]));
    const needle = normal(search.trim());

    return rules.filter((rule) => {
        const value = valueOf(rule, edits);

        return rule.key in edits || (filter !== 'none' || value === null) && normal(`${rule.name} ${names.get(value ?? '') ?? ''}`).includes(needle);
    });
}

/** Месяцы `ГГГГ-ММ`, с которых можно начать, и предложенный: прежний или текущий. */
export function startMonths({ bookStart, start }: Pick<AccrualView, 'bookStart' | 'start'>, today: string): { min: string; max: string; value: string } {
    return { min: bookStart.slice(0, 7), max: today.slice(0, 7), value: (start ?? today).slice(0, 7) };
}

export interface PresetLine {
    key: string;
    accountId: string;
    title: string;
    hint: boolean;
}

/** Строки шаблона по счетам баланса: оплата и начисление одной статьи стоят рядом. */
export function presetGroups(lines: readonly PresetLine[]): PresetLine[][] {
    const groups = new Map<string, PresetLine[]>();
    for (const line of lines) {
        const id = line.key.startsWith('money:') ? line.key : line.accountId;
        groups.set(id, [...(groups.get(id) ?? []), line]);
    }

    return [...groups.values()];
}
