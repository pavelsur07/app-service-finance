import { FieldError } from '@/react/shared/ui/FieldError';
import { useId } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { amountUnused, MAPPING_FIELDS, MAPPING_LABELS } from './import';
import type { MappingField } from './import';
import type { Mapping } from './import.api';

export interface MappingFieldsProps {
    mapping: Mapping;
    /** Колонки файла; null — файла нет (профиль), название вводят руками. */
    columns: readonly string[] | null;
    errors: Partial<Record<MappingField, string>>;
    disabled: boolean;
    onChange: (mapping: Mapping) => void;
}

/** Какая колонка файла — какое поле операции. */
export function MappingFields({ mapping, columns, errors, disabled, onChange }: MappingFieldsProps): JSX.Element {
    const id = useId();

    return (
        <div className="row g-3">
            {MAPPING_FIELDS.map((field) => {
                const unused = field === 'amount' && amountUnused(mapping);
                const error = errors[field];
                const attrs = {
                    id: `${id}-${field}`,
                    name: field,
                    value: mapping[field] ?? '',
                    disabled: disabled || unused,
                    'aria-invalid': error === undefined ? undefined : true,
                    'aria-describedby': error !== undefined || unused ? `${id}-${field}-note` : undefined,
                    onChange: (e: { target: { value: string } }) => onChange({ ...mapping, [field]: e.target.value === '' ? null : e.target.value }),
                };

                return (
                    <div key={field} className="col-12 col-md-6">
                        <label className={cn('form-label', columns !== null && field === 'date' && 'required')} htmlFor={attrs.id}>{MAPPING_LABELS[field]}</label>
                        {columns === null
                            ? <input {...attrs} type="text" className={cn('form-control', error !== undefined && 'is-invalid')} autoComplete="off" placeholder="Заголовок колонки" />
                            : (
                                <select {...attrs} className={cn('form-select', error !== undefined && 'is-invalid')}>
                                    <option value="">— не использовать —</option>
                                    {[...new Set(columns)].map((column) => <option key={column} value={column}>{column}</option>)}
                                </select>
                            )}
                        {error !== undefined && <FieldError id={`${attrs.id}-note`}>{error}</FieldError>}
                        {error === undefined && unused && <div className="form-hint" id={`${attrs.id}-note`}>Не используется: выбран приход или расход.</div>}
                    </div>
                );
            })}
        </div>
    );
}
