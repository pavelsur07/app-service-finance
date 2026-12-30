import { ApiError } from '@/api/client';
import { errorText } from '@/react/shared/ui/Notice';
import type { CategoryCard, FormOptions, FormRequest } from './cashflowCategories.types';

export type FlowKind = NonNullable<FormRequest['flowKind']>;

export const FLOW_KIND_OPTIONS: readonly { value: FlowKind; label: string }[] = [
    { value: 'OPERATING', label: 'Операционная деятельность' },
    { value: 'INVESTING', label: 'Инвестиционная деятельность' },
    { value: 'FINANCING', label: 'Финансовая деятельность' },
];

/** Поля экрана; имена — как в `fields` ответа 422. */
export interface CategoryState {
    name: string;
    code: string;
    description: string;
    status: FormRequest['status'];
    /** Технический вид бывает только у системных статей: там поле закрыто. */
    flowKind: CategoryCard['flowKind'];
    sort: string;
    parent: string;
    allowPlDocument: boolean;
    plCategory: string;
}

/** Предел целого в базе; он же у загрузки из JSON. */
const MAX_SORT = 2_147_483_647;

export type FieldErrors = Partial<Record<keyof CategoryState, string>>;

export interface SaveFailure {
    message: string | null;
    fields: FieldErrors;
}

export const NO_FAILURE: SaveFailure = { message: null, fields: {} };

export function newState(options: FormOptions): CategoryState {
    return { name: '', code: '', description: '', status: 'active', flowKind: 'OPERATING', sort: '0', parent: options.parentId ?? '', allowPlDocument: false, plCategory: '' };
}

export function cardState(card: CategoryCard): CategoryState {
    return {
        name: card.name,
        code: card.code ?? '',
        description: card.description ?? '',
        status: card.status,
        flowKind: card.flowKind,
        sort: String(card.sort),
        parent: card.parentId ?? '',
        allowPlDocument: card.allowPlDocument,
        plCategory: card.plCategoryId ?? '',
    };
}

export const isDirty = (state: CategoryState, initial: CategoryState): boolean => (Object.keys(initial) as (keyof CategoryState)[]).some((key) => state[key] !== initial[key]);

export function validate(state: CategoryState, system: boolean): FieldErrors {
    if (system) {
        return {};
    }

    return {
        ...(state.name.trim() === '' && { name: 'Введите наименование.' }),
        ...((!/^-?\d+$/.test(state.sort.trim()) || Math.abs(Number(state.sort)) > MAX_SORT) && { sort: 'Введите целое число.' }),
    };
}

const orNull = (value: string): string | null => (value.trim() === '' ? null : value.trim());

/** Закрытые поля уходят как null: значение в них сервер отклоняет. */
export function toRequest(state: CategoryState, card: CategoryCard | null, key: string): FormRequest {
    const system = card?.system ?? false;
    const locked = card?.parentLocked ?? false;
    const inherits = locked || state.parent !== '' || state.flowKind === 'TECHNICAL';

    return {
        id: card === null ? key : null,
        name: system ? null : state.name.trim(),
        code: system ? null : orNull(state.code),
        description: orNull(state.description),
        status: state.status,
        flowKind: inherits ? null : (state.flowKind as FlowKind),
        sort: system ? null : Number(state.sort),
        parentId: locked ? null : orNull(state.parent),
        allowPlDocument: state.allowPlDocument,
        plCategoryId: orNull(state.plCategory),
    };
}

const FIELDS: readonly (keyof CategoryState)[] = ['name', 'code', 'description', 'status', 'flowKind', 'sort', 'parent', 'allowPlDocument', 'plCategory'];

/** Отказ сохранения: ошибки известных полей — у полей, остальное — в сводку. */
export function saveFailure(error: unknown): SaveFailure {
    const sent = (error instanceof ApiError ? error.fields : undefined) ?? {};
    const fields: FieldErrors = {};
    const rest: string[] = [];
    Object.entries(sent).forEach(([name, text]) => {
        const field = FIELDS.find((item) => item === name);
        if (field === undefined) {
            rest.push(text);
        } else {
            fields[field] = text;
        }
    });

    return { fields, message: rest.length > 0 ? rest.join(' ') : Object.keys(fields).length > 0 ? null : errorText(error, 'Не удалось сохранить статью. Попробуйте ещё раз.') };
}
