import type { RuleForm, RuleFormValues } from '../common/autoRules.api';

/**
 * Чистая логика формы правила — порт Stimulus `auto_rule_conditions_controller.js` и пикера статьи
 * (`dds_tree_picker.js`): матрица «поле × оператор» по версии сравнения, вид значения, сводка
 * условий, значения для API и ошибки 422 по строкам условий.
 */

export type FormOptions = RuleForm['options'];
export type FieldOption = FormOptions['fields'][number];
export type Version = RuleFormValues['comparison_version'];
type ApiCondition = RuleFormValues['conditions'][number];

/** Условие в форме: пустая строка — не выбрано; `key` — постоянный ключ строки (React, ошибки). */
export interface ConditionDraft {
    key: number;
    group: ApiCondition['group'];
    field: string;
    operator: string;
    counterparty_id: string;
    money_account_id: string;
    value: string;
    value_to: string;
}

export interface FormState {
    name: string;
    /** Как в поле ввода; пусто — null. */
    priority: string;
    mode: RuleFormValues['mode'];
    action: RuleFormValues['action'];
    operation_type: RuleFormValues['operation_type'];
    comparison_version: Version;
    cashflow_category_id: string;
    counterparty_id: string;
    project_direction_id: string;
    responsibility_center_id: string;
    conditions: ConditionDraft[];
}

export const GROUP_LABELS: Readonly<Record<ApiCondition['group'], string>> = {
    REQUIRED: 'Все обязательные',
    ALTERNATIVE: 'Хотя бы одна альтернатива',
    EXCLUSION: 'Исключить при совпадении',
};

export const PLACEHOLDERS: Readonly<Record<string, string>> = {
    CURRENCY: 'RUB',
    IMPORT_SOURCE: 'telegram или __MISSING__',
    IS_TRANSFER: 'true или false',
    DOCUMENT_TYPE: 'Платёжное поручение',
    MERCHANT_MCC: '7372',
    MERCHANT_TERMINAL: 'Идентификатор ТУ',
    MERCHANT_NAME: 'Название из выписки',
};

export const CARD_OPERATIONS = [
    { value: 'PURCHASE', label: 'Покупка' },
    { value: 'REFUND', label: 'Возврат' },
] as const;

const DATE = /^\d{4}-\d{2}-\d{2}$/;

/** Операторы поля в версии сравнения; пусто — поле в этой версии недоступно. */
export function operatorsOf(field: FieldOption | undefined, version: Version): readonly string[] {
    return (version === 2 ? field?.normalized_operators : field?.legacy_operators) ?? [];
}

/** Поля, доступные в версии: остальные в списке не показываются. */
export function availableFields(fields: readonly FieldOption[], version: Version): FieldOption[] {
    return fields.filter((field) => operatorsOf(field, version).length > 0);
}

export interface ValueControl {
    /** Чем задаётся значение; `none` — оператор без значения (Пусто, Заполнено). */
    control: 'counterparty' | 'money_account' | 'none' | 'phrases' | 'card_operation' | 'date' | 'text';
    /** Видно «Значение до» (DATE/AMOUNT + BETWEEN). */
    range: boolean;
    /** Ввод одного варианта оператора не нужен: колонка оператора скрыта. */
    hideOperator: boolean;
    inputMode?: 'numeric' | 'decimal';
    placeholder: string;
}

/** Вид значения условия — как `updateCondition`/`changeValueControl` Stimulus. */
export function valueControl(options: FormOptions, version: Version, field: string, operator: string): ValueControl {
    const op = options.operators.find((o) => o.value === operator);
    const allowed = operatorsOf(options.fields.find((f) => f.value === field), version);
    const base = { range: (field === 'DATE' || field === 'AMOUNT') && operator === 'BETWEEN', hideOperator: allowed.length === 1, placeholder: '' };
    if (field === 'COUNTERPARTY' || field === 'MERCHANT_COUNTERPARTY') {
        return { ...base, control: 'counterparty' };
    }
    if (field === 'MONEY_ACCOUNT') {
        return { ...base, control: 'money_account' };
    }
    if (op?.valueless === true) {
        return { ...base, control: 'none' };
    }
    if (op?.phrase_list === true) {
        return { ...base, control: 'phrases', placeholder: 'По одной фразе на строку' };
    }
    if (field === 'CARD_OPERATION') {
        return { ...base, control: 'card_operation' };
    }
    if (field === 'DATE') {
        return { ...base, control: 'date' };
    }
    const inputMode = ['INN', 'MERCHANT_MCC', 'MERCHANT_TERMINAL'].includes(field) ? 'numeric' : field === 'AMOUNT' ? 'decimal' : undefined;

    return { ...base, control: 'text', inputMode, placeholder: PLACEHOLDERS[field] ?? '' };
}

/**
 * Условие после изменения: недоступное в версии поле → первое доступное, недопустимый оператор →
 * первый допустимый; значения скрытых контролов очищаются (в HTML-форме они не отправлялись).
 * Дата и вид карточной операции, не подходящие контролу, тоже пустеют — как у date/select браузера.
 */
export function normalizeCondition(condition: ConditionDraft, options: FormOptions, version: Version): ConditionDraft {
    const current = options.fields.find((f) => f.value === condition.field);
    const field = operatorsOf(current, version).length > 0 ? current : availableFields(options.fields, version)[0];
    const allowed = operatorsOf(field, version);
    const fieldValue = field?.value ?? '';
    const operator = allowed.includes(condition.operator) ? condition.operator : (allowed[0] ?? '');
    const kind = valueControl(options, version, fieldValue, operator);
    const fits = (value: string, date: boolean): string => (date && value !== '' && !DATE.test(value) ? '' : value);
    let value = '';
    if (kind.control === 'card_operation') {
        value = CARD_OPERATIONS.some((o) => o.value === condition.value) ? condition.value : '';
    } else if (kind.control === 'date') {
        value = fits(condition.value, true);
    } else if (kind.control === 'text' || kind.control === 'phrases') {
        value = condition.value;
    }

    return {
        ...condition,
        field: fieldValue,
        operator,
        counterparty_id: kind.control === 'counterparty' ? condition.counterparty_id : '',
        money_account_id: kind.control === 'money_account' ? condition.money_account_id : '',
        value,
        value_to: kind.range ? fits(condition.value_to, fieldValue === 'DATE') : '',
    };
}

/** Правка строки условия: в ИНН остаются только цифры (как ввод в Stimulus). */
export function updateCondition(condition: ConditionDraft, patch: Partial<Omit<ConditionDraft, 'key'>>, options: FormOptions, version: Version): ConditionDraft {
    const next = { ...condition, ...patch };
    if (patch.value !== undefined && next.field === 'INN') {
        next.value = patch.value.replace(/\D/g, '');
    }

    return normalizeCondition(next, options, version);
}

/** Новое условие — как прототип HTML-формы: первая группа, первое доступное поле, первый оператор. */
export function newCondition(key: number, options: FormOptions, version: Version): ConditionDraft {
    const group = (options.groups[0]?.value ?? 'REQUIRED') as ApiCondition['group'];

    return normalizeCondition({ key, group, field: '', operator: '', counterparty_id: '', money_account_id: '', value: '', value_to: '' }, options, version);
}

export interface SummaryLabels {
    /** id контрагента → подпись (из ответа формы и выбранные в пикере). */
    counterparties: ReadonlyMap<string, string>;
}

/**
 * Сводка условий по группам (REQUIRED → ALTERNATIVE → EXCLUSION): «Все обязательные · Поле оператор
 * значение [до X] · …» — строка на непустую группу, как `renderSummary` Stimulus.
 */
export function summaryLines(conditions: readonly ConditionDraft[], options: FormOptions, version: Version, labels: SummaryLabels): string[] {
    const groups = new Map<string, string[]>(Object.keys(GROUP_LABELS).map((group) => [group, []]));
    for (const c of conditions) {
        const field = options.fields.find((f) => f.value === c.field);
        const operator = options.operators.find((o) => o.value === c.operator);
        const list = groups.get(c.group);
        if (list === undefined || field === undefined || operator === undefined) {
            continue;
        }
        const kind = valueControl(options, version, c.field, c.operator);
        const detail = {
            counterparty: labels.counterparties.get(c.counterparty_id) ?? '',
            money_account: options.money_accounts.find((a) => a.value === c.money_account_id)?.label ?? '',
            card_operation: CARD_OPERATIONS.find((o) => o.value === c.value)?.label ?? '',
            none: '',
            phrases: c.value,
            date: c.value,
            text: c.value,
        }[kind.control].trim().replace(/\s+/gu, ' ');
        const comparator = c.field === 'INN' ? 'равно' : operator.label.trim().toLowerCase();
        const rangeEnd = kind.range && c.value_to !== '' ? `до ${c.value_to}` : '';
        list.push([field.label.trim(), comparator, detail, rangeEnd].filter((part) => part !== '').join(' '));
    }

    return [...groups].filter(([, list]) => list.length > 0).map(([group, list]) => `${GROUP_LABELS[group as ApiCondition['group']]} · ${list.join(' · ')}`);
}

/** Значения ответа GET формы → состояние формы; ключи условий — 0…n−1. */
export function formState(values: RuleFormValues): FormState {
    return {
        name: values.name,
        priority: values.priority === null ? '' : String(values.priority),
        mode: values.mode,
        action: values.action,
        operation_type: values.operation_type,
        comparison_version: values.comparison_version,
        cashflow_category_id: values.cashflow_category_id ?? '',
        counterparty_id: values.counterparty_id ?? '',
        project_direction_id: values.project_direction_id ?? '',
        responsibility_center_id: values.responsibility_center_id ?? '',
        conditions: values.conditions.map((c, key) => ({
            key,
            group: c.group,
            field: c.field,
            operator: c.operator,
            counterparty_id: c.counterparty_id ?? '',
            money_account_id: c.money_account_id ?? '',
            value: c.value ?? '',
            value_to: c.value_to ?? '',
        })),
    };
}

const orNull = (value: string): string | null => (value === '' ? null : value);

/** Состояние → `values` для preview/save: пусто — null (как неотправленное поле HTML-формы). */
export function apiValues(state: FormState): RuleFormValues {
    const priority = state.priority.trim();

    return {
        name: state.name,
        priority: priority === '' ? null : Number(priority),
        mode: state.mode,
        action: state.action,
        operation_type: state.operation_type,
        comparison_version: state.comparison_version,
        cashflow_category_id: orNull(state.cashflow_category_id),
        counterparty_id: orNull(state.counterparty_id),
        project_direction_id: orNull(state.project_direction_id),
        responsibility_center_id: orNull(state.responsibility_center_id),
        conditions: state.conditions.map((c) => ({
            group: c.group,
            field: c.field,
            operator: c.operator,
            counterparty_id: orNull(c.counterparty_id),
            money_account_id: orNull(c.money_account_id),
            value: orNull(c.value),
            value_to: orNull(c.value_to),
        })),
    };
}

/** Ключ ошибки строки условия: `c{key}` (вся строка) или `c{key}.{поле}`. */
export const conditionErrorKey = (key: number, name?: string): string => (name === undefined ? `c${key}` : `c${key}.${name}`);

/**
 * Ошибки 422 по путям формы → по ключам строк: `conditions.N…` относится к N-й отправленной строке,
 * после удаления строк индекс сдвинулся бы — ключ нет. Прочие пути как есть.
 */
export function errorsByKey(fields: Readonly<Record<string, string>>, sent: readonly ConditionDraft[]): Record<string, string> {
    const result: Record<string, string> = {};
    for (const [path, message] of Object.entries(fields)) {
        const match = /^conditions\.(\d+)(?:\.(.+))?$/.exec(path);
        const condition = match === null ? undefined : sent[Number(match[1])];
        result[condition === undefined || match === null ? path : conditionErrorKey(condition.key, match[2])] = message;
    }

    return result;
}

export type Flow = 'in' | 'out';

/** Направление статьи по типу операции: «Любое» — без фильтра. */
export function categoryDirection(operationType: FormState['operation_type']): Flow | null {
    return operationType === 'INFLOW' ? 'in' : operationType === 'OUTFLOW' ? 'out' : null;
}

/**
 * Смена типа операции: выбранная статья-лист другого направления сбрасывается с пояснением
 * (`onDirectionChange` пикера статьи); группа и статья «both» остаются.
 */
export function categoryAfterDirection(categoryId: string, categories: FormOptions['categories'], direction: Flow | null): { categoryId: string; note: string | null } {
    const category = categories.find((c) => c.id === categoryId);
    const leaf = category !== undefined && !categories.some((c) => c.parent_id === category.id);
    if (category === undefined || !leaf || direction === null || category.flow === 'both' || category.flow === direction) {
        return { categoryId, note: null };
    }

    return { categoryId: '', note: `Статья «${category.name}» не подходит для ${direction === 'in' ? 'притока' : 'оттока'} и сброшена. Выберите другую.` };
}
