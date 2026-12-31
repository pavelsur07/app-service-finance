import { apiFetch } from '@/api/client';
import { CHOICES } from './categoryForm';
import type { CategoryState, FieldName } from './categoryForm';
import type { FormOptions } from './plCategories.types';

/** Ответы `/pl-categories/assistant/*` (PLAssistantController); в OpenAPI их нет. */
const URL = '/pl-categories/assistant';

export interface Period {
    from: string;
    to: string;
}

export interface Impact {
    period: string;
    rows: { name: string; before: string; after: string; delta: string }[];
    operations: number;
    depends: string[];
    changes: string[];
    /** Отпечаток данных расчёта: изменился — прежний расчёт устарел. */
    revision: string;
}

export interface Advice {
    state: string;
    paths: Record<string, string>;
    partial: boolean;
    similar: string[];
    reason?: string;
    question?: string;
    fields?: Record<string, unknown>;
}

interface FormulaReport {
    paths: Record<string, string>;
    issues: { ids: string[]; message: string }[];
}

export const ADVICE_STATES: Partial<Record<string, string>> = {
    disabled: 'ИИ отключён.',
    stale: 'Данные изменились. Запросите подсказку заново.',
    budget: 'Достигнут лимит ИИ.',
    failed: 'Не удалось получить подсказку. Повторите запрос.',
};

const POLL_MS = 15_000;

export interface ImpactRequest extends Period {
    /** Пусто — новая статья. */
    id: string;
    fields: CategoryState;
}

export interface AdviceRequest {
    id: string;
    goal: 'create' | 'edit' | 'formula';
    title: string;
    instruction: string;
}

export function compareImpact(body: ImpactRequest, csrfToken: string, signal: AbortSignal): Promise<Impact> {
    return apiFetch(`${URL}/impact`, { method: 'POST', body, csrfToken, signal });
}

/** Ошибки синтаксиса и ссылок дерева с этой формулой; пустая строка — ошибок нет. */
export async function checkFormula(id: string, { parent, type, code, formula }: CategoryState, csrfToken: string, signal: AbortSignal): Promise<string> {
    const report = await apiFetch<FormulaReport>(`${URL}/formula`, { method: 'POST', body: { id, parent, type, code, formula }, csrfToken, signal });

    return report.issues.map((issue) => `${issue.ids.map((item) => report.paths[item]).join(' → ')} — ${issue.message}`).join(' ');
}

const pause = (signal: AbortSignal): Promise<void> => new Promise((resolve, reject) => {
    const timer = window.setTimeout(resolve, POLL_MS);
    signal.addEventListener('abort', () => { window.clearTimeout(timer); reject(signal.reason); }, { once: true });
});

/** Подсказка ИИ; пока сервер её готовит, состояние перечитывается. */
export async function requestAdvice(body: AdviceRequest, csrfToken: string, signal: AbortSignal): Promise<Advice> {
    let advice = await apiFetch<Advice>(`${URL}/advice`, { method: 'POST', body, csrfToken, signal });
    while (advice.state === 'pending') {
        await pause(signal);
        advice = await apiFetch<Advice>(`${URL}/advice-status`, { method: 'POST', body, csrfToken, signal });
    }

    return advice;
}

export interface Suggestion {
    field: FieldName;
    label: string;
    value: string;
}

const ADVISED: readonly { field: FieldName; label: string }[] = [
    { field: 'name', label: 'Название' },
    { field: 'parent', label: 'Родитель' },
    { field: 'code', label: 'Код' },
    { field: 'flow', label: 'Направление' },
    { field: 'expenseType', label: 'Вид расхода' },
    { field: 'type', label: 'Тип' },
    { field: 'formula', label: 'Формула' },
    { field: 'format', label: 'Формат' },
];

/** Что из подсказки отличается от формы и в ней допустимо: чужой родитель или неизвестный вариант отбрасывается. */
export function suggestions(fields: Record<string, unknown>, state: CategoryState, options: FormOptions): Suggestion[] {
    const allowed = (field: FieldName, value: string): boolean => {
        if (field === 'parent') {
            return value === '' || options.parents.some((item) => item.id === value);
        }

        return field === 'type' || field === 'flow' || field === 'expenseType' || field === 'format' ? CHOICES[field].some((item) => item.value === value) : true;
    };

    return ADVISED.flatMap(({ field, label }) => {
        const value = fields[field];

        return typeof value === 'string' && value !== state[field] && allowed(field, value) ? [{ field, label, value }] : [];
    });
}

export const withSuggestions = (state: CategoryState, chosen: readonly Suggestion[]): CategoryState => ({ ...state, ...Object.fromEntries(chosen.map(({ field, value }) => [field, value])) });

/** Отмена подстановки: поля, которые после неё правили руками, остаются. */
export function undoSuggestions(state: CategoryState, before: CategoryState, chosen: readonly Suggestion[]): CategoryState {
    return { ...state, ...Object.fromEntries(chosen.filter(({ field, value }) => state[field] === value).map(({ field }) => [field, before[field]])) };
}
