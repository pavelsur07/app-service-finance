import { FieldError } from '@/react/shared/ui/FieldError';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { CHOICES } from './categoryForm';
import type { CategoryState, FieldErrors, FieldName } from './categoryForm';
import type { FormOptions } from './plCategories.types';

export interface CategoryFieldsProps {
    isNew: boolean;
    options: FormOptions;
    state: CategoryState;
    errors: FieldErrors;
    onField: (patch: Partial<CategoryState>) => void;
}

export const fieldId = (name: FieldName): string => `pl-category-${name}`;

/** Подпись, поле, ошибка и подсказка. */
export function Field({ name, label, error, hint, required = false, children }: { name: FieldName; label: string; error: string | undefined; hint?: string; required?: boolean; children: ReactNode }): JSX.Element {
    return (
        <>
            <label className={cn('form-label', required && 'required')} htmlFor={fieldId(name)}>{label}</label>
            {children}
            {error !== undefined && <FieldError id={`${fieldId(name)}-error`}>{error}</FieldError>}
            {hint !== undefined && <div className="form-hint">{hint}</div>}
        </>
    );
}

export const control = (name: FieldName, error: string | undefined): { id: string; 'aria-invalid': boolean; 'aria-describedby': string | undefined } => ({
    id: fieldId(name),
    'aria-invalid': error !== undefined,
    'aria-describedby': error === undefined ? undefined : `${fieldId(name)}-error`,
});

/** «Основные данные» статьи ОПиУ. */
export function CategoryFields({ isNew, options, state, errors, onField }: CategoryFieldsProps): JSX.Element {
    // Числа — текстом: number-поле отдаёт недопечатанное «5e» пустым, и порядок расчёта стёрся бы молча.
    const text = (name: 'name' | 'code' | 'weightInParent' | 'sortOrder' | 'calcOrder', extra: { maxLength?: number; inputMode?: 'numeric'; placeholder?: string; className?: string } = {}): JSX.Element => (
        <input
            {...control(name, errors[name])}
            {...extra}
            className={cn('form-control', extra.className, errors[name] !== undefined && 'is-invalid')}
            value={state[name]}
            onChange={(e) => onField({ [name]: name === 'weightInParent' ? e.target.value.replace(',', '.') : e.target.value })}
        />
    );
    const select = (name: 'type' | 'flow' | 'expenseType' | 'format', disabled = false): JSX.Element => (
        <select {...control(name, errors[name])} className={cn('form-select', errors[name] !== undefined && 'is-invalid')} disabled={disabled} value={state[name]} onChange={(e) => onField({ [name]: e.target.value })}>
            {CHOICES[name].map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
        </select>
    );

    return (
        <div className="row g-3">
            <div className="col-md-8"><Field name="name" label="Наименование" error={errors.name} required>{text('name', { maxLength: 255, placeholder: 'Например, Выручка с СПП' })}</Field></div>
            <div className="col-md-4">
                <Field name="code" label="Код" error={errors.code} hint="Латинские буквы, цифры и _. Уникален в компании, используется в формулах.">
                    <div className="input-group">
                        {text('code', { maxLength: 64, className: 'font-monospace' })}
                        <CopyButton text={state.code} />
                    </div>
                </Field>
            </div>
            <div className={isNew ? 'col-md-9' : 'col-md-6'}>
                <Field name="parent" label="Родитель" error={errors.parent} hint="Строка-родитель в дереве ОПиУ.">
                    <select {...control('parent', errors.parent)} className={cn('form-select', errors.parent !== undefined && 'is-invalid')} value={state.parent} onChange={(e) => onField({ parent: e.target.value })}>
                        <option value="">Корневая статья</option>
                        {options.parents.map((item) => <option key={item.id} value={item.id}>{`${'—'.repeat(item.level - 1)} ${item.name}`.trim()}</option>)}
                    </select>
                </Field>
            </div>
            {!isNew && <div className="col-md-3"><Field name="sortOrder" label="Сортировка" error={errors.sortOrder} hint="Меньше — выше в списке.">{text('sortOrder', { inputMode: 'numeric' })}</Field></div>}
            <div className="col-md-3"><Field name="type" label="Тип строки" error={errors.type}>{select('type')}</Field></div>
            <div className="col-md-6">
                <Field name="flow" label="Движение" error={errors.flow} hint={`Составная строка может быть нейтральной.${isNew ? '' : ' Смена движения пересчитает ОПиУ по всем документам статьи.'}`}>{select('flow')}</Field>
            </div>
            <div className="col-md-6"><Field name="expenseType" label="Тип расхода" error={errors.expenseType} hint="Доступно для строк с движением «Расход».">{select('expenseType', state.flow !== 'EXPENSE')}</Field></div>
            <div className="col-md-4"><Field name="format" label="Формат" error={errors.format}>{select('format')}</Field></div>
            <div className="col-md-4"><Field name="weightInParent" label="Вес в родителе" error={errors.weightInParent} hint="Знак вклада в итог родителя (+1 / −1).">{text('weightInParent')}</Field></div>
            <div className="col-md-4"><Field name="calcOrder" label="Порядок расчёта" error={errors.calcOrder} hint="Очередь вычисления зависимых строк.">{text('calcOrder', { inputMode: 'numeric' })}</Field></div>
        </div>
    );
}

function CopyButton({ text }: { text: string }): JSX.Element {
    const [copied, setCopied] = useState('');
    const done = copied !== '' && copied === text;

    return (
        <button
            type="button"
            className="btn"
            disabled={text === ''}
            aria-label={done ? 'Код скопирован' : 'Скопировать код'}
            // Буфер обмена недоступен — молча: код виден в поле.
            onClick={() => { navigator.clipboard?.writeText(text).then(() => setCopied(text), () => undefined); }}
        >
            <i className={done ? 'ti ti-check' : 'ti ti-copy'} aria-hidden="true" />
        </button>
    );
}
