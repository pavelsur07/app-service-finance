import { ReferenceField } from '@/react/shared/reference-picker';
import { FieldError } from '@/react/shared/ui/FieldError';
import type { ReactNode } from 'react';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { DirectoryReference } from '@/react/shared/reference-picker/References';
import type { FormOptions } from './document.api';
import { DESCRIPTION_LIMIT, HEADER_LABELS, headerFieldId } from './documentForm';
import type { DocumentState, FieldErrors, HeaderField, Inherited } from './documentForm';
import { errorId, fieldAttrs, inputClass } from './fields';
import type { CenterOption, FieldAttrs } from './fields';

export interface HeaderFieldsProps {
    options: FormOptions;
    centers: readonly CenterOption[];
    state: DocumentState;
    errors: FieldErrors;
    counterpartyLabel: string | undefined;
    /** Сколько операций получили новый проект или ЦФО. */
    inheritNote: string | null;
    onChange: (patch: Partial<DocumentState>) => void;
    onInherited: (field: Inherited, value: string) => void;
    onCounterparty: (item: PickerItem | null) => void;
}

const COUNTER_ID = 'doc-description-counter';

/** «Основные данные» документа. */
export function HeaderFields({ options, centers, state, errors, counterpartyLabel, inheritNote, onChange, onInherited, onCounterparty }: HeaderFieldsProps): JSX.Element {
    const attrs = (name: HeaderField, hint?: string): FieldAttrs => fieldAttrs(headerFieldId(name), errors[name], hint);
    const field = (name: HeaderField, control: ReactNode, required = false): JSX.Element => (
        <div className="mb-3">
            <label className={required ? 'form-label required' : 'form-label'} htmlFor={headerFieldId(name)}>{HEADER_LABELS[name]}</label>
            {control}
            {errors[name] !== undefined && <FieldError id={errorId(headerFieldId(name))}>{errors[name]}</FieldError>}
        </div>
    );

    return (
        <section className="card vf-card vf-docform-section" aria-labelledby="doc-section-main">
            <div className="card-header"><h2 className="card-title" id="doc-section-main">Основные данные</h2></div>
            <div className="card-body">
                <div className="vf-reference-grid">
                    {field('date', <input {...attrs('date')} type="date" className={inputClass(errors.date)} value={state.date} onChange={(e) => onChange({ date: e.target.value })} />, true)}
                    {field('type', (
                        <select {...attrs('type')} className={inputClass(errors.type, 'form-select')} value={state.type} onChange={(e) => onChange({ type: e.target.value })}>
                            {options.types.map((type) => <option key={type.value} value={type.value}>{type.label}</option>)}
                        </select>
                    ), true)}
                    {field('number', <input {...attrs('number')} type="text" className={inputClass(errors.number)} maxLength={255} placeholder="Например, 1204-Л" autoComplete="off" value={state.number} onChange={(e) => onChange({ number: e.target.value })} />)}
                    {field('counterpartyId', <DirectoryReference
                        value={state.counterpartyId}
                        valueLabel={counterpartyLabel}
                        placeholder="Не выбран"
                        onParty={onCounterparty}
                        buttonProps={attrs('counterpartyId')}
                    />)}
                    {field('projectDirectionId', <DirectoryReference
                        projects={options.projects}
                        value={state.projectId}
                        placeholder="Без проекта"
                        onChange={(id) => onInherited('projectId', id)}
                        buttonProps={attrs('projectDirectionId')}
                    />)}
                    {field('responsibilityCenterId', (
                        <ReferenceField
                            dictionary="centers"
                            items={centers}
                            buttonProps={attrs('responsibilityCenterId')}
                            value={state.centerId}
                            placeholder="Не указан"
                            allLabel="Не указан"
                            onChange={(id) => onInherited('centerId', id)}
                        />
                    ))}
                    <div className="vf-docform-fields__wide">
                        <p className="vf-docform-inherit">Проект и ЦФО подставляются во все операции документа. В любой операции их можно изменить: такая операция будет отмечена, а изменения шапки её не затронут.</p>
                        <div role="status">{inheritNote !== null && <div className="vf-docform-inherit-notice">{inheritNote}</div>}</div>
                    </div>
                    <div className="vf-docform-fields__wide">
                        {field('description', <textarea {...attrs('description', COUNTER_ID)} className={inputClass(errors.description)} rows={3} maxLength={DESCRIPTION_LIMIT} value={state.description} onChange={(e) => onChange({ description: e.target.value })} />)}
                        <div className="vf-docform-counter" id={COUNTER_ID}>{state.description.length} из {DESCRIPTION_LIMIT}</div>
                    </div>
                </div>
            </div>
        </section>
    );
}
