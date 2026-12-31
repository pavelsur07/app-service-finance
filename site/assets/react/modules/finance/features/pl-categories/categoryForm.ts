import { fieldFailure } from '@/react/shared/lib/fieldFailure';
import type { FieldFailure } from '@/react/shared/lib/fieldFailure';
import type { CategoryCard, FormOptions, FormRequest } from './plCategories.types';

/** Поля экрана; имена — как в `fields` ответа 422 и в расчёте влияния. */
export interface CategoryState {
    name: string;
    code: string;
    parent: string;
    sortOrder: string;
    type: FormRequest['type'];
    flow: FormRequest['flow'];
    expenseType: FormRequest['expenseType'];
    format: FormRequest['format'];
    weightInParent: string;
    formula: string;
    calcOrder: string;
}

export type FieldName = keyof CategoryState;
export type FieldErrors = Partial<Record<FieldName, string>>;
export type SaveFailure = FieldFailure<FieldName>;

export const NO_FAILURE: SaveFailure = { message: null, fields: {} };

type Choices<F extends FieldName> = readonly { value: CategoryState[F]; label: string }[];

export const CHOICES: { type: Choices<'type'>; flow: Choices<'flow'>; expenseType: Choices<'expenseType'>; format: Choices<'format'> } = {
    type: [
        { value: 'LEAF_INPUT', label: 'Лист (из фактов)' },
        { value: 'SUBTOTAL', label: 'Итог (subtotal)' },
        { value: 'KPI', label: 'Показатель (KPI)' },
    ],
    flow: [
        { value: 'INCOME', label: 'Доход' },
        { value: 'EXPENSE', label: 'Расход' },
        { value: 'NONE', label: 'Нейтральная / составная' },
    ],
    expenseType: [
        { value: 'variable', label: 'Переменные' },
        { value: 'opex', label: 'Операционные' },
        { value: 'other', label: 'Прочие' },
    ],
    format: [
        { value: 'MONEY', label: 'Деньги' },
        { value: 'PERCENT', label: '%' },
        { value: 'RATIO', label: 'Коэф.' },
        { value: 'QTY', label: 'Кол-во' },
    ],
};

/** Предел целого в базе. */
const MAX_INT = 2_147_483_647;

export function newState(options: FormOptions): CategoryState {
    return {
        name: '', code: '', parent: options.parentId ?? '', sortOrder: '0', type: 'LEAF_INPUT', flow: 'NONE', expenseType: 'other',
        format: 'MONEY', weightInParent: '1', formula: '', calcOrder: '',
    };
}

export function cardState(card: CategoryCard): CategoryState {
    return {
        name: card.name,
        code: card.code ?? '',
        parent: card.parentId ?? '',
        sortOrder: String(card.sortOrder),
        type: card.type,
        flow: card.flow,
        expenseType: card.expenseType,
        format: card.format,
        // «-0.5000» → «-0.5», «10.0000» → «10».
        weightInParent: card.weightInParent.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, ''),
        formula: card.formula ?? '',
        calcOrder: card.calcOrder === null ? '' : String(card.calcOrder),
    };
}

export const isDirty = (state: CategoryState, initial: CategoryState): boolean => (Object.keys(initial) as FieldName[]).some((key) => state[key] !== initial[key]);

const isInt = (value: string): boolean => /^-?\d+$/.test(value.trim()) && Math.abs(Number(value)) <= MAX_INT;

export function validate(state: CategoryState): FieldErrors {
    return {
        ...(state.name.trim() === '' && { name: 'Введите наименование.' }),
        ...(!isInt(state.sortOrder) && { sortOrder: 'Введите целое число.' }),
        ...(!/^-?\d{1,6}(\.\d{1,4})?$/.test(state.weightInParent.trim()) && { weightInParent: 'Введите число меньше миллиона, до 4 знаков после точки.' }),
        ...(state.calcOrder.trim() !== '' && !isInt(state.calcOrder) && { calcOrder: 'Введите целое число.' }),
    };
}

const orNull = (value: string): string | null => (value.trim() === '' ? null : value.trim());

/** @param key ключ повтора новой статьи; null — правка */
export function toRequest(state: CategoryState, key: string | null): FormRequest {
    const calcOrder = orNull(state.calcOrder);

    return {
        id: key,
        name: state.name.trim(),
        code: orNull(state.code),
        parent: orNull(state.parent),
        // Новую статью сервер ставит последней среди соседних.
        sortOrder: key === null ? Number(state.sortOrder) : null,
        type: state.type,
        flow: state.flow,
        expenseType: state.expenseType,
        format: state.format,
        weightInParent: state.weightInParent.trim(),
        formula: orNull(state.formula),
        calcOrder: calcOrder === null ? null : Number(calcOrder),
    };
}

const FIELDS: readonly FieldName[] = ['name', 'code', 'parent', 'sortOrder', 'type', 'flow', 'expenseType', 'format', 'weightInParent', 'formula', 'calcOrder'];

export const saveFailure = (error: unknown): SaveFailure => fieldFailure(error, FIELDS, 'Не удалось сохранить статью. Попробуйте ещё раз.');

/** Значение поля словами: вариант списка, название родителя или сам текст. */
export function valueLabel(field: FieldName, value: string, options: FormOptions): string {
    if (field === 'parent') {
        return value === '' ? 'корневая статья' : (options.parents.find((item) => item.id === value)?.name ?? value);
    }
    const choices: readonly { value: string; label: string }[] | undefined = field === 'type' || field === 'flow' || field === 'expenseType' || field === 'format' ? CHOICES[field] : undefined;

    return choices?.find((item) => item.value === value)?.label ?? (value === '' ? 'пусто' : value);
}
