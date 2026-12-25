import { useId } from 'react';
import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import type { Option } from '../deals-list/deals.types';

interface FieldProps {
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    required?: boolean;
    autoFocus?: boolean;
    className?: string;
}

interface ControlAttributes {
    id: string;
    'aria-required': boolean;
    'aria-invalid': boolean;
    'aria-describedby': string | undefined;
    'data-autofocus': true | undefined;
}

function Field({ label, error, required = false, autoFocus = false, className, children }: Omit<FieldProps, 'value' | 'onChange'> & { children: (attributes: ControlAttributes) => ReactNode }): JSX.Element {
    const id = useId();
    const errorId = `${id}-error`;

    return (
        <div className={cn('mb-3', className)}>
            <label className={cn('form-label', required && 'required')} htmlFor={id}>{label}</label>
            {children({
                id,
                'aria-required': required,
                'aria-invalid': error !== undefined,
                'aria-describedby': error === undefined ? undefined : errorId,
                'data-autofocus': autoFocus ? true : undefined,
            })}
            {error !== undefined && <div className="invalid-feedback" id={errorId}>{error}</div>}
        </div>
    );
}

interface InputFieldProps extends FieldProps {
    type?: 'text' | 'date';
    decimal?: boolean;
    maxLength?: number;
}

export function InputField({ value, onChange, type = 'text', decimal = false, maxLength, ...field }: InputFieldProps): JSX.Element {
    return (
        <Field {...field}>
            {(attributes) => (
                <input
                    {...attributes}
                    type={type}
                    className={cn('form-control', field.error !== undefined && 'is-invalid')}
                    inputMode={decimal ? 'decimal' : undefined}
                    autoComplete="off"
                    maxLength={maxLength}
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                />
            )}
        </Field>
    );
}

interface SelectFieldProps extends FieldProps {
    options: readonly Option[];
    /** Пункт без значения: выбор обязателен, но ещё не сделан. */
    placeholder?: string;
}

export function SelectField({ value, onChange, options, placeholder, ...field }: SelectFieldProps): JSX.Element {
    return (
        <Field {...field}>
            {(attributes) => (
                <select {...attributes} className={cn('form-select', field.error !== undefined && 'is-invalid')} value={value} onChange={(event) => onChange(event.target.value)}>
                    {placeholder !== undefined && <option value="">{placeholder}</option>}
                    {options.map((option) => <option key={option.id} value={option.id}>{option.label}</option>)}
                </select>
            )}
        </Field>
    );
}
