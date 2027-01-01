import { FieldError } from '@/react/shared/ui/FieldError';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { creationKey } from '@/react/shared/lib/creationKey';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { useLeaveGuard } from '@/react/shared/lib/useLeaveGuard';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { createCounterparty, ROUTES, updateCounterparty } from './counterparties.api';
import { TYPES } from './counterparties.types';
import type { CounterpartiesPageProps, CounterpartyRow } from './counterparties.types';
import { initialState, isDirty, NO_FAILURE, saveFailure, toRequest, validate } from './counterpartyForm';
import type { Failure, FieldName, FormState } from './counterpartyForm';
import { CounterpartyShell } from './CounterpartyShell';
import { ShownNameNote } from './ShownNameNote';

export interface CounterpartyEditorProps extends Pick<CounterpartiesPageProps, 'canWrite' | 'csrfToken'> {
    /** null — новый контрагент. */
    card: CounterpartyRow | null;
}

const fieldId = (name: FieldName): string => `counterparty-${name}`;

/** Создание и правка контрагента. После сохранения — список. */
export function CounterpartyEditor({ card, canWrite, csrfToken }: CounterpartyEditorProps): JSX.Element {
    const [initial] = useState(() => initialState(card));
    const [state, setState] = useState(initial);
    // Один ключ на открытую форму: повтор после обрыва связи не создаёт второго контрагента.
    const [key] = useState(creationKey);
    const [failure, setFailure] = useState(NO_FAILURE);
    const [failures, setFailures] = useState(0);
    const [saving, setSaving] = useState(false);
    const formRef = useRef<HTMLFormElement>(null);
    const allowLeave = useLeaveGuard(isDirty(state, initial));
    useReloadOnReturn(saving);

    // После отказа — на первое поле с ошибкой, без ошибок у полей — на сводку.
    useEffect(() => {
        if (failures > 0) {
            (formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]') ?? formRef.current?.querySelector<HTMLElement>('[role="alert"]'))?.focus();
        }
    }, [failures]);

    const fail = (next: Failure): void => {
        setFailure(next);
        setFailures((count) => count + 1);
        setSaving(false);
    };
    const patch = (name: FieldName, value: string): void => {
        setState((current: FormState) => ({ ...current, [name]: value }));
        setFailure((current) => ({ message: null, fields: { ...current.fields, [name]: undefined } }));
    };
    const submit = async (event: FormEvent): Promise<void> => {
        event.preventDefault();
        if (saving || !canWrite) {
            return;
        }
        const fields = validate(state);
        if (Object.keys(fields).length > 0) {
            fail({ message: null, fields });

            return;
        }
        setSaving(true);
        setFailure(NO_FAILURE);
        try {
            await (card === null ? createCounterparty(toRequest(state, key), csrfToken) : updateCounterparty(card.id, toRequest(state, null), csrfToken));
        } catch (error) {
            fail(saveFailure(error));

            return;
        }
        // Кнопка остаётся выключенной до ухода со страницы.
        leaveNotice(card === null ? 'Контрагент добавлен' : 'Контрагент обновлён');
        allowLeave();
        window.location.assign(ROUTES.index);
    };
    const row = (name: FieldName, label: string, hint: string | null, control: (attributes: { id: string; 'aria-invalid': boolean; 'aria-describedby': string | undefined }) => ReactNode): JSX.Element => {
        const error = failure.fields[name];
        const described = [error !== undefined && `${fieldId(name)}-error`, hint !== null && `${fieldId(name)}-hint`].filter(Boolean).join(' ');

        return (
            <div className="mb-3">
                <label className={cn('form-label', (name === 'name' || name === 'type') && 'required')} htmlFor={fieldId(name)}>{label}</label>
                {control({ id: fieldId(name), 'aria-invalid': error !== undefined, 'aria-describedby': described || undefined })}
                {error !== undefined && <FieldError id={`${fieldId(name)}-error`}>{error}</FieldError>}
                {hint !== null && <div id={`${fieldId(name)}-hint`} className="form-hint">{hint}</div>}
            </div>
        );
    };
    const input = (name: 'name' | 'inn' | 'kpp', label: string, hint: string | null, extra: { maxLength?: number; inputMode?: 'numeric' }): JSX.Element => row(name, label, hint, (attributes) => (
        <input {...attributes} {...extra} type="text" autoComplete="off" className={cn('form-control', attributes['aria-invalid'] && 'is-invalid')} value={state[name]} onChange={(e) => patch(name, e.target.value)} />
    ));

    return (
        <CounterpartyShell
            current={card === null ? 'Новый' : card.name}
            title={card === null ? 'Новый контрагент' : (
                <>
                    {canWrite ? 'Редактировать контрагента' : 'Контрагент'}
                    {card.archived && <span className="badge bg-secondary-lt vf-status align-middle ms-2">В архиве</span>}
                </>
            )}
            actions={card !== null && <a href={ROUTES.settlements(card.id)} className="btn btn-outline-secondary">Взаиморасчёты контрагента</a>}
        >
            <form ref={formRef} className="card vf-form mb-4" noValidate onSubmit={(event) => void submit(event)}>
                <div className="card-body">
                    {!canWrite && <div className="alert alert-info">Изменять контрагентов могут сотрудники с правом изменять финансы.</div>}
                    {failure.message !== null && <div className="alert alert-danger" role="alert" tabIndex={-1}>{failure.message}</div>}
                    <fieldset disabled={!canWrite || saving}>
                        {input('name', 'Наименование', null, { maxLength: 255 })}
                        {card !== null && <ShownNameNote card={card} canWrite={canWrite} />}
                        {input('inn', 'ИНН', '10 или 12 цифр', { inputMode: 'numeric' })}
                        {input('kpp', 'КПП', '9 цифр, только вместе с ИНН', { inputMode: 'numeric' })}
                        {row('type', 'Тип', null, (attributes) => (
                            <select {...attributes} className={cn('form-select', attributes['aria-invalid'] && 'is-invalid')} value={state.type} onChange={(e) => patch('type', e.target.value)}>
                                {TYPES.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
                            </select>
                        ))}
                    </fieldset>
                </div>
                <div className="card-footer">
                    <a href={ROUTES.index} className="btn">{canWrite ? 'Отмена' : 'К контрагентам'}</a>
                    {canWrite && <button type="submit" className="btn btn-primary" disabled={saving}>{saving ? 'Сохраняю…' : 'Сохранить'}</button>}
                </div>
            </form>
        </CounterpartyShell>
    );
}
