import type { CashAccount, CashRule, RuleChange, RuleFilter } from './cash.types';

export const CREATE = 'create';

/** Несохранённые правки: ключ правила → счёт, `create` или null — убрать. */
export type RuleEdits = Readonly<Record<string, string | null>>;

export const valueOf = (rule: CashRule, edits: RuleEdits): string | null => (rule.key in edits ? edits[rule.key] ?? null : rule.accountId);

/** Правка, равная сохранённому, — не правка. */
export function withEdit(edits: RuleEdits, rule: CashRule, value: string | null): RuleEdits {
    const { [rule.key]: _, ...rest } = edits;

    return value === rule.accountId ? rest : { ...rest, [rule.key]: value };
}

/** После перечитывания остаются правки строк, которые ещё есть и отличаются. */
export const keepEdits = (edits: RuleEdits, rows: readonly CashRule[]): RuleEdits => rows.reduce<RuleEdits>((kept, rule) => (rule.key in edits ? withEdit(kept, rule, edits[rule.key] ?? null) : kept), {});

export const toChanges = (edits: RuleEdits): RuleChange[] => Object.entries(edits).map(([key, accountId]) => ({ key, accountId }));

/** Денежные счета, занятые другими счетами ДДС, с учётом правок. */
export const takenMoney = (rows: readonly CashRule[], edits: RuleEdits, key: string): ReadonlySet<string> =>
    new Set(rows.filter((rule) => rule.section === 'money' && rule.key !== key).map((rule) => valueOf(rule, edits)).filter((id): id is string => id !== null && id !== CREATE));

/** Счета, которые можно назначить строке: денежные — свободные, статье — без счетов площадок. */
export function accountsFor(rule: CashRule, rows: readonly CashRule[], accounts: readonly CashAccount[], edits: RuleEdits): CashAccount[] {
    if (rule.section === 'money') {
        const taken = takenMoney(rows, edits, rule.key);

        return accounts.filter((account) => account.use === 'money' && !taken.has(account.id));
    }

    return accounts.filter((account) => account.use === 'counter' && (rule.parent !== null || !account.marketplace));
}

const normal = (text: string): string => text.toLowerCase().replaceAll('ё', 'е');

const FILTERS: Record<RuleFilter, (rule: CashRule, edits: RuleEdits) => boolean> = {
    all: () => true,
    none: (rule, edits) => valueOf(rule, edits) === null,
    exceptions: (rule) => rule.parent !== null,
};

export const countOf = (rows: readonly CashRule[], filter: RuleFilter, edits: RuleEdits): number => rows.filter((rule) => FILTERS[filter](rule, edits)).length;

/** Отбор строк; статья остаётся на экране, если подошло её исключение. */
export function visibleRules(rows: readonly CashRule[], accounts: readonly CashAccount[], edits: RuleEdits, filter: RuleFilter, search: string): CashRule[] {
    const names = new Map(accounts.map((account) => [account.id, account.name]));
    const needle = normal(search.trim());
    const fits = (rule: CashRule): boolean => FILTERS[filter](rule, edits) && normal(`${rule.name} ${names.get(valueOf(rule, edits) ?? '') ?? ''}`).includes(needle);
    const shown = new Set(rows.filter(fits).flatMap((rule) => (rule.parent === null ? [rule.key] : [rule.key, rule.parent])));

    return rows.filter((rule) => shown.has(rule.key));
}

/** Строки шаблона: статья без счёта с единственным вариантом и предложенная связь денежного счёта. */
export const presetRows = (rows: readonly CashRule[]): { rule: CashRule; accountId: string }[] => rows.flatMap((rule) => {
    const only = rule.section !== 'money' && !rule.marketplaces && rule.options.length === 1 ? rule.options[0] : undefined;
    const accountId = rule.suggested ?? only;

    return rule.parent === null && rule.accountId === null && rule.unavailable === null && accountId !== undefined ? [{ rule, accountId }] : [];
});
