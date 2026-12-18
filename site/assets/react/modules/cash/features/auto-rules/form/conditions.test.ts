import { describe, expect, it } from 'vitest';
import type { RuleFormValues } from '../common/autoRules.api';
import {
    apiValues, availableFields, categoryAfterDirection, categoryDirection, errorsByKey, formState, newCondition,
    normalizeCondition, operatorsOf, summaryLines, updateCondition, valueControl,
} from './conditions';
import type { ConditionDraft, FormOptions } from './conditions';

const TEXT = ['CONTAINS', 'NOT_CONTAINS', 'EQUAL', 'ANY_PHRASE', 'ALL_WORDS', 'NONE_PHRASES', 'STARTS_WITH', 'ENDS_WITH', 'EMPTY', 'NOT_EMPTY'];
const field = (value: string, label: string, legacy: string[], normalized: string[]): FormOptions['fields'][number] => (
    { value, label, legacy_operators: legacy, normalized_operators: normalized }
);
const op = (value: string, label: string, valueless = false, phrases = false): FormOptions['operators'][number] => (
    { value, label, valueless, phrase_list: phrases }
);

// Матрица — как CashTransactionAutoRuleConditionField::operators() (inventory §2.2).
const options: FormOptions = {
    modes: [], actions: [], operation_types: [], comparison_versions: [], projects: [], responsibility_centers: [],
    categories: [
        { id: 'g', name: 'Расходы', level: 1, parent_id: null, flow: 'out', disabled: true },
        { id: 'rent', name: 'Аренда', level: 2, parent_id: 'g', flow: 'out', disabled: false },
        { id: 'misc', name: 'Прочее', level: 1, parent_id: null, flow: 'both', disabled: false },
    ],
    money_accounts: [{ value: 'acc', label: 'Расчётный (RUB)' }],
    groups: [{ value: 'REQUIRED', label: 'Обязательное' }, { value: 'ALTERNATIVE', label: 'Альтернатива' }, { value: 'EXCLUSION', label: 'Исключение' }],
    fields: [
        field('COUNTERPARTY', 'Контрагент (точное совпадение)', ['EQUAL'], ['EQUAL']),
        field('INN', 'ИНН контрагента (точно)', ['CONTAINS'], ['CONTAINS']),
        field('DATE', 'Дата операции', ['EQUAL', 'BETWEEN'], ['EQUAL', 'BETWEEN']),
        field('AMOUNT', 'Сумма', ['EQUAL', 'GREATER_THAN', 'LESS_THAN', 'BETWEEN'], ['EQUAL', 'GREATER_THAN', 'LESS_THAN', 'BETWEEN']),
        field('DESCRIPTION', 'Назначение платежа', ['CONTAINS', 'NOT_CONTAINS', 'EQUAL'], TEXT),
        field('MONEY_ACCOUNT', 'Денежный счёт (точное совпадение)', ['EQUAL'], ['EQUAL']),
        field('MERCHANT_NAME', 'Название продавца в выписке', [], TEXT),
        field('CARD_OPERATION', 'Вид карточной операции', [], ['EQUAL']),
    ],
    operators: [
        op('EQUAL', 'Точно равно'), op('GREATER_THAN', 'Больше'), op('LESS_THAN', 'Меньше'), op('BETWEEN', 'Между'),
        op('NOT_CONTAINS', 'Не содержит'), op('CONTAINS', 'Содержит'), op('ANY_PHRASE', 'Содержит любую фразу', false, true),
        op('ALL_WORDS', 'Содержит все слова'), op('NONE_PHRASES', 'Не содержит ни одной фразы', false, true),
        op('STARTS_WITH', 'Начинается с'), op('ENDS_WITH', 'Заканчивается на'), op('EMPTY', 'Пусто', true), op('NOT_EMPTY', 'Заполнено', true),
    ],
};

const cond = (patch: Partial<ConditionDraft>): ConditionDraft => ({
    key: 0, group: 'REQUIRED', field: 'DESCRIPTION', operator: 'CONTAINS', counterparty_id: '', money_account_id: '', value: '', value_to: '', ...patch,
});

describe('матрица «поле × оператор» по версии', () => {
    it('карточные поля и фразы — только в версии 2', () => {
        expect(availableFields(options.fields, 1).map((f) => f.value)).not.toContain('MERCHANT_NAME');
        expect(availableFields(options.fields, 2).map((f) => f.value)).toContain('CARD_OPERATION');
        expect(operatorsOf(options.fields[4], 1)).toEqual(['CONTAINS', 'NOT_CONTAINS', 'EQUAL']);
        expect(operatorsOf(options.fields[4], 2)).toContain('ANY_PHRASE');
    });

    it('недоступное в версии поле → первое доступное, недопустимый оператор → первый допустимый', () => {
        expect(normalizeCondition(cond({ field: 'MERCHANT_NAME', operator: 'ANY_PHRASE', value: 'x' }), options, 1))
            .toMatchObject({ field: 'COUNTERPARTY', operator: 'EQUAL', value: '' });
        expect(normalizeCondition(cond({ operator: 'ANY_PHRASE', value: 'a\nb' }), options, 1)).toMatchObject({ operator: 'CONTAINS', value: 'a\nb' });
        expect(normalizeCondition(cond({ operator: 'ANY_PHRASE', value: 'a\nb' }), options, 2)).toMatchObject({ operator: 'ANY_PHRASE', value: 'a\nb' });
    });

    it('смена поля: допустимый оператор остаётся, недопустимый сбрасывается, скрытые значения очищаются', () => {
        const amount = cond({ field: 'AMOUNT', operator: 'BETWEEN', value: '10,00', value_to: '20,00' });
        expect(updateCondition(amount, { field: 'DATE' }, options, 2)).toMatchObject({ operator: 'BETWEEN', value: '', value_to: '' });
        expect(updateCondition(amount, { field: 'DESCRIPTION' }, options, 2)).toMatchObject({ operator: 'CONTAINS', value: '10,00', value_to: '' });
        expect(updateCondition(amount, { field: 'COUNTERPARTY' }, options, 2)).toMatchObject({ operator: 'EQUAL', value: '', value_to: '' });
        expect(updateCondition(cond({ field: 'COUNTERPARTY', operator: 'EQUAL', counterparty_id: 'k' }), { field: 'MONEY_ACCOUNT' }, options, 2))
            .toMatchObject({ counterparty_id: '', money_account_id: '' });
        expect(updateCondition(cond({ value: 'PURCHASE' }), { field: 'CARD_OPERATION' }, options, 2)).toMatchObject({ value: 'PURCHASE' });
        expect(updateCondition(cond({ value: 'кофе' }), { field: 'CARD_OPERATION' }, options, 2)).toMatchObject({ value: '' });
    });

    it('без значения — Пусто/Заполнено; «до» — только DATE/AMOUNT + BETWEEN', () => {
        expect(updateCondition(cond({ value: 'x' }), { operator: 'EMPTY' }, options, 2).value).toBe('');
        expect(valueControl(options, 2, 'DESCRIPTION', 'EMPTY').control).toBe('none');
        expect(valueControl(options, 2, 'AMOUNT', 'BETWEEN')).toMatchObject({ range: true, control: 'text', inputMode: 'decimal' });
        expect(valueControl(options, 2, 'AMOUNT', 'GREATER_THAN').range).toBe(false);
        expect(updateCondition(cond({ field: 'AMOUNT', operator: 'BETWEEN', value_to: '5' }), { operator: 'EQUAL' }, options, 2).value_to).toBe('');
    });

    it('вид значения: фразы, карточная операция, дата, числовой ввод, подсказки, скрытый оператор', () => {
        expect(valueControl(options, 2, 'DESCRIPTION', 'NONE_PHRASES')).toMatchObject({ control: 'phrases', placeholder: 'По одной фразе на строку' });
        expect(valueControl(options, 2, 'CARD_OPERATION', 'EQUAL')).toMatchObject({ control: 'card_operation', hideOperator: true });
        expect(valueControl(options, 2, 'DATE', 'EQUAL')).toMatchObject({ control: 'date', hideOperator: false });
        expect(valueControl(options, 2, 'INN', 'CONTAINS')).toMatchObject({ control: 'text', inputMode: 'numeric', hideOperator: true });
        expect(valueControl(options, 2, 'MERCHANT_NAME', 'CONTAINS').placeholder).toBe('Название из выписки');
        expect(valueControl(options, 1, 'DESCRIPTION', 'CONTAINS').hideOperator).toBe(false);
    });

    it('ИНН — только цифры; дата не в формате Y-m-d пустеет', () => {
        expect(updateCondition(cond({ field: 'INN' }), { value: '77-01 23a' }, options, 2).value).toBe('770123');
        expect(updateCondition(cond({ field: 'DATE', operator: 'EQUAL' }), { value: '01.02.2026' }, options, 2).value).toBe('');
        expect(updateCondition(cond({ field: 'DATE', operator: 'EQUAL' }), { value: '2026-02-01' }, options, 2).value).toBe('2026-02-01');
    });

    it('новое условие — первая группа, первое поле, первый оператор', () => {
        expect(newCondition(7, options, 2)).toEqual(cond({ key: 7, field: 'COUNTERPARTY', operator: 'EQUAL' }));
    });
});

describe('сводка условий', () => {
    it('группы по порядку, «равно» для ИНН, подписи значений, «до», схлопнутые пробелы', () => {
        const lines = summaryLines([
            cond({ key: 1, group: 'EXCLUSION', operator: 'NONE_PHRASES', value: 'возврат\n  кешбэк' }),
            cond({ key: 2, field: 'INN', value: '7701234567' }),
            cond({ key: 3, field: 'AMOUNT', operator: 'BETWEEN', value: '10', value_to: '20' }),
            cond({ key: 4, group: 'ALTERNATIVE', field: 'COUNTERPARTY', operator: 'EQUAL', counterparty_id: 'k' }),
            cond({ key: 5, group: 'ALTERNATIVE', field: 'MONEY_ACCOUNT', operator: 'EQUAL', money_account_id: 'acc' }),
            cond({ key: 6, field: 'DESCRIPTION', operator: 'NOT_EMPTY' }),
            cond({ key: 7, field: 'CARD_OPERATION', operator: 'EQUAL', value: 'REFUND' }),
        ], options, 2, { counterparties: new Map([['k', 'ООО Ромашка']]) });

        expect(lines).toEqual([
            'Все обязательные · ИНН контрагента (точно) равно 7701234567 · Сумма между 10 до 20 · Назначение платежа заполнено · Вид карточной операции точно равно Возврат',
            'Хотя бы одна альтернатива · Контрагент (точное совпадение) точно равно ООО Ромашка · Денежный счёт (точное совпадение) точно равно Расчётный (RUB)',
            'Исключить при совпадении · Назначение платежа не содержит ни одной фразы возврат кешбэк',
        ]);
    });

    it('пустых групп и условий без поля нет', () => {
        expect(summaryLines([], options, 2, { counterparties: new Map() })).toEqual([]);
        expect(summaryLines([cond({ field: 'NOPE' })], options, 2, { counterparties: new Map() })).toEqual([]);
    });
});

describe('значения для API и ошибки', () => {
    const values: RuleFormValues = {
        name: 'Аренда', priority: 5, mode: 'automatic', action: 'FILL', operation_type: 'OUTFLOW', comparison_version: 2,
        cashflow_category_id: 'rent', counterparty_id: null, project_direction_id: null, responsibility_center_id: null,
        conditions: [{ group: 'REQUIRED', field: 'DESCRIPTION', operator: 'ANY_PHRASE', counterparty_id: null, money_account_id: null, value: 'аренда\nофис', value_to: null }],
    };

    it('туда и обратно: пусто ↔ null, приоритет числом, переводы строк фраз сохраняются', () => {
        const state = formState(values);
        expect(state.conditions[0]).toMatchObject({ key: 0, counterparty_id: '', value: 'аренда\nофис' });
        expect(apiValues(state)).toEqual(values);
        expect(apiValues({ ...state, priority: ' ', cashflow_category_id: '' })).toMatchObject({ priority: null, cashflow_category_id: null });
    });

    it('conditions.N → ключ отправленной строки; прочие пути как есть', () => {
        const sent = [cond({ key: 4 }), cond({ key: 9 })];
        expect(errorsByKey({ name: 'Укажите название', 'conditions.1.value': 'Укажите значение', 'conditions.0': 'Повтор', conditions: 'Добавьте условие', 'conditions.5.value': 'x' }, sent))
            .toEqual({ name: 'Укажите название', 'c9.value': 'Укажите значение', c4: 'Повтор', conditions: 'Добавьте условие', 'conditions.5.value': 'x' });
    });

    it('статья другого направления сбрасывается при смене типа операции, группа и «both» — нет', () => {
        expect(categoryDirection('ANY')).toBeNull();
        expect(categoryAfterDirection('rent', options.categories, 'in')).toEqual({ categoryId: '', note: 'Статья «Аренда» не подходит для притока и сброшена. Выберите другую.' });
        expect(categoryAfterDirection('rent', options.categories, 'out').categoryId).toBe('rent');
        expect(categoryAfterDirection('rent', options.categories, categoryDirection('ANY')).categoryId).toBe('rent');
        expect(categoryAfterDirection('g', options.categories, 'in').categoryId).toBe('g');
        expect(categoryAfterDirection('misc', options.categories, 'in').categoryId).toBe('misc');
    });
});
