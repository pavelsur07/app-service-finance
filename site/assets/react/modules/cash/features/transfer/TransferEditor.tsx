import { useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { creationKey } from '@/react/shared/lib/creationKey';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { useLeaveGuard } from '@/react/shared/lib/useLeaveGuard';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { Modal } from '@/react/shared/ui/Modal';
import type { PageProps } from '../operation/types';
import { ROUTES } from '../transactions-list/transactions.api';
import { transferApi } from './transfer.api';
import type { Card, FormOptions } from './transfer.api';
import { fieldId, TransferFields } from './TransferFields';
import { cardState, fieldLines, isDirty, newState, NO_FAILURE, sameCurrency, saveFailure, toRequest, validate, withoutErrors } from './transferForm';
import type { SaveFailure, TransferState } from './transferForm';

export interface TransferEditorProps extends PageProps {
    /** null — новый перевод. */
    card: Card | null;
    options: FormOptions;
    onReload: () => void;
}

/** Создание и правка перевода. После сохранения — страница перевода. */
export function TransferEditor({ card, options, csrfToken, canWrite, onReload }: TransferEditorProps): JSX.Element {
    const { accounts } = options;
    const api = useMemo(() => transferApi(csrfToken), [csrfToken]);
    const [initial] = useState<TransferState>(() => (card === null ? newState(options) : cardState(card)));
    const [state, setState] = useState(initial);
    // Один ключ на открытую форму: повтор после обрыва связи не создаёт второй перевод.
    const [key] = useState(creationKey);
    const [failure, setFailure] = useState(NO_FAILURE);
    const [failures, setFailures] = useState(0);
    const [saving, setSaving] = useState(false);
    /** Куда уходят с несохранёнными правками; null — окно закрыто. */
    const [leaveHref, setLeaveHref] = useState<string | null>(null);
    const rootRef = useRef<HTMLDivElement>(null);
    const editable = canWrite && (card === null || card.actions.edit);
    const dirty = isDirty(state, initial, accounts);
    const allowLeave = useLeaveGuard(dirty, setLeaveHref);
    useReloadOnReturn(saving);

    // После отказа — на первое поле с ошибкой, без ошибок у полей — на сводку.
    useEffect(() => {
        if (failures > 0) {
            const target = rootRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]') ?? rootRef.current?.querySelector<HTMLElement>('.dds-op__summary');
            target?.focus();
            target?.scrollIntoView({ block: 'center' });
        }
    }, [failures]);

    const fail = (next: SaveFailure): void => {
        setFailure(next);
        setFailures((count) => count + 1);
    };
    const leave = (href: string): void => {
        allowLeave();
        window.location.assign(href);
    };
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (saving || !editable || failure.conflict !== null) {
            return;
        }
        const fields = validate(state, accounts);
        if (Object.keys(fields).length > 0) {
            fail({ ...NO_FAILURE, fields });

            return;
        }
        setSaving(true);
        setFailure(NO_FAILURE);
        const saved: Promise<string> = card === null
            ? api.create(toRequest(state, accounts, { key })).then(({ id }) => id)
            : api.update(card.id, toRequest(state, accounts, { version: card.version })).then(() => card.id);
        saved.then(
            // Кнопка остаётся выключенной до ухода со страницы.
            (id) => {
                leaveNotice(card === null ? 'Перевод создан.' : 'Перевод изменён.');
                leave(ROUTES.transfer(id));
            },
            (error: unknown) => {
                fail(saveFailure(error, card === null));
                setSaving(false);
            },
        );
    };

    return (
        <div className="dds-op" ref={rootRef}>
            <div className="dds-op__head">
                <div className="dds-op__heading">
                    <h1 className="dds-op__title">{card === null ? 'Перевод между счетами' : 'Правка перевода'}</h1>
                    {card !== null && dirty && <span className="dds-badge dds-badge--dirty">Есть несохранённые изменения</span>}
                </div>
            </div>
            <FailureSummary failure={failure} onReload={() => { allowLeave(); onReload(); }} />
            {canWrite && card !== null && card.edit_blocked_reason !== null && <div className="dds-op__banner dds-op__banner--info" role="note">{card.edit_blocked_reason}</div>}
            <div className="vf-cx-grid">
                <div className="dds-op__main">
                    <form id="cash-transfer-form" className="dds-op__form" noValidate onSubmit={submit}>
                        <TransferFields
                            original={card}
                            options={options}
                            state={state}
                            errors={failure.fields}
                            disabled={!editable || saving || failure.conflict !== null}
                            onField={(patch) => {
                                setState((current) => ({ ...current, ...patch }));
                                setFailure((current) => withoutErrors(current, patch, sameCurrency({ ...state, ...patch }, accounts)));
                            }}
                        />
                    </form>
                </div>
                <aside className="dds-op__aside">
                    <section className="dds-card" aria-labelledby="cash-transfer-help-title">
                        <h2 className="dds-card__title" id="cash-transfer-help-title">Как это работает</h2>
                        <p className="dds-info__note">Укажите фактически списанную и фактически полученную суммы. Курс валютного перевода рассчитается из них.</p>
                        <p className="dds-info__note">{card === null ? 'Перевод создаст две операции: списание и поступление. Комиссию банка внесите отдельной операцией.' : 'Обе операции перевода изменятся вместе.'}</p>
                    </section>
                </aside>
            </div>
            <div className="dds-op__bar">
                <span className="dds-op__status" role="status">{!editable ? 'Только просмотр' : card === null ? 'Перевод ещё не создан' : dirty ? 'Есть несохранённые изменения' : 'Все изменения сохранены'}</span>
                <div className="dds-op__actions">
                    <a href={card === null ? ROUTES.index : ROUTES.transfer(card.id)} className="btn dds-op__btn">{editable ? 'Отмена' : 'Назад'}</a>
                    {editable && (
                        <button type="submit" form="cash-transfer-form" className="btn btn-primary dds-op__save" disabled={saving || failure.conflict !== null || (card !== null && !dirty)}>
                            {saving ? 'Сохраняю…' : card === null ? 'Создать перевод' : 'Сохранить перевод'}
                        </button>
                    )}
                </div>
            </div>
            {leaveHref !== null && (
                <Modal
                    title="Выйти без сохранения?"
                    onClose={() => setLeaveHref(null)}
                    footer={
                        <>
                            <button type="button" className="btn" onClick={() => leave(leaveHref)}>Выйти без сохранения</button>
                            <button type="button" className="btn btn-primary" data-autofocus onClick={() => setLeaveHref(null)}>Остаться</button>
                        </>
                    }
                >
                    <p className="mb-0">Внесённые изменения будут потеряны.</p>
                </Modal>
            )}
        </div>
    );
}

function FailureSummary({ failure, onReload }: { failure: SaveFailure; onReload: () => void }): JSX.Element | null {
    const lines = fieldLines(failure.fields);
    if (failure.message === null && lines.length === 0) {
        return null;
    }

    return (
        <div className="dds-op__summary" role="alert" tabIndex={-1}>
            <strong>{failure.message === null ? `Не удалось сохранить: ${lines.length}. Исправьте отмеченные поля.` : 'Не удалось сохранить.'}</strong>
            <ul>
                {failure.message !== null && <li>{failure.message}</li>}
                {lines.map(({ name, text }) => (
                    <li key={text}>
                        {name === null ? text : <a href={`#${fieldId(name)}`} className="alert-link" onClick={(e) => { e.preventDefault(); document.getElementById(fieldId(name))?.focus(); }}>{text}</a>}
                    </li>
                ))}
            </ul>
            {failure.conflict === 'changed' && <button type="button" className="btn btn-sm" onClick={onReload}>Открыть новую версию</button>}
            {failure.conflict === 'saved' && <a href={ROUTES.index} className="alert-link">К операциям ДДС</a>}
        </div>
    );
}
