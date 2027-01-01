import type { AccrualRule, AccrualTransfer, AccrualView, CashAccount, RuleFilter } from './cash.types';
import { number } from './reviewModel';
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

/** Влияние ручных документов на прибыль; неполная сумма не выдаётся за полную. */
export function manualEffect(amount: string, count: number, partial: number): string {
    const effect = partial < count ? ` Влияние на прибыль: ${amount}.` : '';

    return partial > 0 ? `${effect} Сумма известна не полностью, документов: ${number(partial)}.` : effect;
}

/** Итог сверки. В `missing` входят и проводки удалённых документов: их может быть больше, чем документов. */
export function transferStatus({ total, missing, matched, manual }: Pick<AccrualTransfer, 'total' | 'missing' | 'matched' | 'manual'>): string {
    if (!matched) {
        return `Требуют проведения или отмены: ${number(missing)}. Документов ОПиУ за период: ${number(total)}`;
    }

    if (manual > 0) {
        return `Сервис начислил всё, что может. Провести вручную: ${number(manual)} из ${number(total)}`;
    }

    return total === 0 ? 'Документов ОПиУ за период нет' : `Все документы ОПиУ начислены: ${number(total)}`;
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
