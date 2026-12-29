import { useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { creationKey } from '@/react/shared/lib/creationKey';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { ConfirmDialog } from '../transactions-list/TransactionDialogs';
import { cashApi, ROUTES } from '../transactions-list/transactions.api';
import { operationApi } from './operation.api';
import type { Card, FormOptions } from './operation.api';
import { OperationEditorView } from './OperationEditorView';
import { cardState, isDirty, newState, saveFailure, toRequest, validate } from './operationForm';
import type { OperationState, SaveFailure } from './operationForm';
import type { PageProps } from './types';
import { useCreateDocument } from './useCreateDocument';
import { useLeaveGuard } from './useLeaveGuard';

export interface OperationEditorProps extends PageProps {
    /** null — новая операция. */
    card: Card | null;
    options: FormOptions;
    onReload: () => void;
}

const NO_FAILURE: SaveFailure = { message: null, fields: {}, recorded: false };

/** Создание и правка операции. После сохранения — список с фильтрами, с которыми открыли форму. */
export function OperationEditor({ card, options, csrfToken, canWrite, onReload }: OperationEditorProps): JSX.Element {
    const api = useMemo(() => operationApi(csrfToken), [csrfToken]);
    const cash = useMemo(() => cashApi(csrfToken), [csrfToken]);
    const [initial] = useState<OperationState>(() => (card === null ? newState(options) : cardState(card)));
    const [state, setState] = useState(initial);
    // Один ключ на открытую форму: повтор после обрыва связи не создаёт вторую операцию.
    const [key] = useState(() => (card === null ? creationKey() : null));
    const [counterpartyLabel, setCounterpartyLabel] = useState(() => {
        const counterparty = card?.counterparty ?? null;

        return counterparty === null ? undefined : counterparty.name + (counterparty.is_archived ? ' (архив)' : '');
    });
    const [failure, setFailure] = useState(NO_FAILURE);
    const [failures, setFailures] = useState(0);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [saving, setSaving] = useState(false);
    const [dialog, setDialog] = useState<'leave' | 'delete' | null>(null);
    const rootRef = useRef<HTMLDivElement>(null);
    const dirty = isDirty(state, initial);
    const allowLeave = useLeaveGuard(dirty);
    const listHref = ROUTES.index + window.location.search;
    const showError = (error: unknown): void => setNotice({ variant: 'danger', text: errorText(error) });
    const pnlDocument = useCreateDocument(cash, card?.id ?? '', showError);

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
    const leave = (text?: string): void => {
        if (text !== undefined) {
            leaveNotice(text);
        }
        allowLeave();
        window.location.assign(listHref);
    };
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (saving) {
            return;
        }
        const fields = validate(state);
        if (Object.keys(fields).length > 0) {
            fail({ ...NO_FAILURE, fields });

            return;
        }
        setSaving(true);
        setNotice(null);
        setFailure(NO_FAILURE);
        const request = toRequest(state, key);
        const saved: Promise<unknown> = card === null ? api.create(request) : api.update(card.id, request);
        saved.then(
            // Кнопка остаётся выключенной до ухода со страницы.
            () => leave(card === null ? 'Операция добавлена.' : 'Операция сохранена.'),
            (error: unknown) => {
                fail(saveFailure(error, card === null));
                setSaving(false);
            },
        );
    };

    return (
        <div ref={rootRef}>
            <OperationEditorView
                card={card}
                options={options}
                state={state}
                failure={failure}
                recordedHref={failure.recorded && key !== null ? ROUTES.show(key) : null}
                notice={notice}
                onNoticeClose={() => setNotice(null)}
                dirty={dirty}
                saving={saving}
                editable={canWrite && (card === null || card.actions.edit)}
                counterpartyLabel={counterpartyLabel}
                listHref={listHref}
                api={api}
                onField={(patch) => setState((current) => ({ ...current, ...patch }))}
                onCounterparty={(item: PickerItem | null) => {
                    setCounterpartyLabel(item?.label);
                    setState((current) => ({ ...current, counterparty_id: item?.id ?? '' }));
                }}
                onSubmit={submit}
                onCancel={(event) => {
                    if (dirty) {
                        event.preventDefault();
                        setDialog('leave');
                    }
                }}
                onDelete={() => setDialog('delete')}
                onRestore={() => {
                    if (card !== null) {
                        cash.restore([card.id]).then(onReload, showError);
                    }
                }}
                creatingDocument={pnlDocument.busy}
                onCreateDocument={pnlDocument.start}
            />
            {pnlDocument.dialog}
            {dialog === 'delete' && card !== null && (
                <ConfirmDialog
                    title="Удалить операцию?"
                    text={`Операция исчезнет из остатков и отчёта о движении денег.${card.documents.length > 0 ? ` Документы ОПиУ (${card.documents.length}) останутся без изменений.` : ''} Операцию можно восстановить во вкладке «Удалённые».`}
                    confirmLabel="Удалить"
                    confirmClass="btn-danger"
                    onConfirm={() => api.remove(card.id).then(() => leave('Операция удалена.'))}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog === 'leave' && (
                <Modal
                    title="Выйти без сохранения?"
                    onClose={() => setDialog(null)}
                    footer={
                        <>
                            <button type="button" className="btn" onClick={() => leave()}>Выйти без сохранения</button>
                            <button type="button" className="btn btn-primary" data-autofocus onClick={() => setDialog(null)}>Остаться</button>
                        </>
                    }
                >
                    <p className="mb-0">Внесённые изменения будут потеряны.</p>
                </Modal>
            )}
        </div>
    );
}
