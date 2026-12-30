import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { creationKey } from '@/react/shared/lib/creationKey';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { useLeaveGuard } from '@/react/shared/lib/useLeaveGuard';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { Modal } from '@/react/shared/ui/Modal';
import { formatAmount, fromKopecks, kopecks } from './amounts';
import { documentApi, ROUTES } from './document.api';
import type { Card, FormOptions } from './document.api';
import { DocumentEditorView } from './DocumentEditorView';
import { addRow, cardState, changeInherited, duplicateRow, isDirty, newState, patchRow, removeRow, saveFailure, toRequest, totalsOf, validate, withoutErrors } from './documentForm';
import type { DocumentState, Flow, Inherited, SaveFailure } from './documentForm';
import { centerOptions } from './fields';
import { HeaderFields } from './HeaderFields';
import { OperationsSection } from './OperationsSection';

export interface DocumentPageProps {
    csrfToken: string;
    canWrite: boolean;
}

export interface DocumentEditorProps extends DocumentPageProps {
    mode: 'new' | 'copy' | 'edit';
    /** Правка — сохранённый документ, копия — её заполнение, создание — null. */
    card: Card | null;
    /** Документ, с которого снимают копию. */
    sourceId?: string;
    options: FormOptions;
    onReload: () => void;
}

const NO_FAILURE: SaveFailure = { message: null, fields: {}, conflict: null };
const INHERIT_NOTE_MS = 8000;

/** Создание, копия и правка документа ОПиУ. После сохранения — журнал с последними фильтрами. */
export function DocumentEditor({ mode, card, sourceId, options, csrfToken, canWrite, onReload }: DocumentEditorProps): JSX.Element {
    const api = useMemo(() => documentApi(csrfToken), [csrfToken]);
    const saved = mode === 'edit' ? card : null;
    const [initial] = useState<DocumentState>(() => (card === null ? newState(options) : cardState(card, mode === 'copy')));
    const [state, setState] = useState(initial);
    // Один ключ на открытую форму: повтор после обрыва связи не создаёт второй документ.
    const [key] = useState(creationKey);
    const [counterpartyLabel, setCounterpartyLabel] = useState(card?.counterparty?.name);
    const [inheritNote, setInheritNote] = useState<string | null>(null);
    const [failure, setFailure] = useState(NO_FAILURE);
    const [failures, setFailures] = useState(0);
    const [saving, setSaving] = useState(false);
    const [focusKey, setFocusKey] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    /** Куда уходят с несохранёнными правками; null — окно закрыто. */
    const [leaveHref, setLeaveHref] = useState<string | null>(null);
    const rootRef = useRef<HTMLDivElement>(null);
    const summaryRef = useRef<HTMLDivElement>(null);
    const addRef = useRef<HTMLButtonElement>(null);

    const editable = canWrite && (saved === null || saved.actions.edit);
    const dirty = editable && isDirty(state, initial);
    const allowLeave = useLeaveGuard(dirty, setLeaveHref);
    const flows = useMemo(() => new Map<string, Flow>(options.categories.map((category) => [category.id, category.flow])), [options.categories]);
    const totals = useMemo(() => totalsOf(state, flows, saved?.basis?.direction ?? null), [state, flows, saved]);
    const rest = saved?.basis ? kopecks(saved.basis.available) - totals.sum : null;

    // После отказа — на первое поле с ошибкой, без ошибок у полей — на сводку.
    useEffect(() => {
        if (failures > 0) {
            const target = rootRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]') ?? summaryRef.current;
            target?.scrollIntoView({ block: 'center' });
            target?.focus({ preventScroll: true });
        }
    }, [failures]);
    useEffect(() => {
        if (inheritNote === null) {
            return undefined;
        }
        const timer = window.setTimeout(() => setInheritNote(null), INHERIT_NOTE_MS);

        return () => window.clearTimeout(timer);
    }, [inheritNote]);

    // «Назад» после сохранения: браузер мог вернуть замершую страницу с прежними данными и ключом.
    useEffect(() => {
        const comeBack = (event: PageTransitionEvent): void => {
            if (event.persisted && saving) {
                window.location.reload();
            }
        };
        window.addEventListener('pageshow', comeBack);

        return () => window.removeEventListener('pageshow', comeBack);
    }, [saving]);

    const fail = (next: SaveFailure): void => {
        setFailure(next);
        setFailures((count) => count + 1);
    };
    const leave = (href: string, text?: string): void => {
        if (text !== undefined) {
            leaveNotice(text);
        }
        allowLeave();
        window.location.assign(href);
    };
    const changeInheritedField = (field: Inherited, value: string): void => {
        const label = field === 'projectId'
            ? options.projects.find((project) => project.id === value)?.name
            : centerOptions(options, card, 'header').find((center) => center.id === value)?.label;
        const next = changeInherited(state, field, value, label ?? '');
        setState(next.state);
        setFailure((current) => withoutErrors(current, null, { [field]: value }));
        setInheritNote(next.note);
    };
    /** Строка, которой ещё не было, получает фокус. */
    const insert = (next: DocumentState): void => {
        const known = new Set(state.rows.map((row) => row.key));
        setState(next);
        setFocusKey(next.rows.find((row) => !known.has(row.key))?.key ?? null);
    };
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (saving || !editable) {
            return;
        }
        const fields = validate(state);
        if (Object.keys(fields).length > 0) {
            fail({ ...NO_FAILURE, fields });

            return;
        }
        setSaving(true);
        setFailure(NO_FAILURE);
        const request = saved === null
            ? api.create(toRequest(state, { idempotencyKey: key, sourceId }))
            : api.update(saved.id, toRequest(state, { version: saved.version }));
        const { rows } = state;
        request.then(
            // Кнопка остаётся выключенной до ухода со страницы.
            () => leave(ROUTES.list, saved === null ? 'Документ ОПиУ создан.' : 'Документ ОПиУ сохранён.'),
            (error: unknown) => {
                setSaving(false);
                fail(saveFailure(error, saved === null, rows));
            },
        );
    };
    const counterparty = useCallback((item: PickerItem | null): void => {
        setCounterpartyLabel(item?.label);
        setFailure((current) => withoutErrors(current, null, { counterpartyId: true }));
        setState((current) => ({ ...current, counterpartyId: item?.id ?? '' }));
    }, []);

    return (
        <div ref={rootRef}>
            <DocumentEditorView
                mode={mode}
                card={saved}
                state={state}
                totals={totals}
                failure={failure}
                summaryRef={summaryRef}
                dirty={dirty}
                saving={saving}
                editable={editable}
                savedHref={failure.conflict === 'saved' ? ROUTES.show(key) : null}
                header={(
                    <HeaderFields
                        options={options}
                        centers={centerOptions(options, card, 'header')}
                        state={state}
                        errors={failure.fields}
                        counterpartyLabel={counterpartyLabel}
                        inheritNote={inheritNote}
                        onChange={(patch) => {
                            setState((current) => ({ ...current, ...patch }));
                            setFailure((current) => withoutErrors(current, null, patch));
                        }}
                        onInherited={changeInheritedField}
                        onCounterparty={counterparty}
                    />
                )}
                operations={(
                    <OperationsSection
                        options={options}
                        centers={centerOptions(options, card, 'operation')}
                        state={state}
                        totals={totals}
                        errors={failure.fields}
                        currency={saved?.currency ?? 'RUB'}
                        rest={rest}
                        focusKey={focusKey}
                        addRef={addRef}
                        onAdd={() => insert(addRow(state))}
                        onDuplicate={(row) => insert(duplicateRow(state, row))}
                        onRemove={(row) => {
                            setState(removeRow(state, row));
                            setFailure((current) => withoutErrors(current, row, state.rows.find(({ key: rowKey }) => rowKey === row) ?? {}));
                            addRef.current?.focus();
                        }}
                        onPatch={(row, patch) => {
                            setState((current) => patchRow(current, row, patch));
                            setFailure((current) => withoutErrors(current, row, patch));
                        }}
                    />
                )}
                onFill={() => rest !== null && insert(addRow(state, formatAmount(fromKopecks(rest))))}
                onSubmit={submit}
                onDelete={() => setDeleting(true)}
                onReopen={() => {
                    allowLeave();
                    onReload();
                }}
            />
            {deleting && saved !== null && (
                <ConfirmDialog
                    title="Удалить документ?"
                    text={`Документ со всеми операциями перемещается в «Удалённые» и исключается из ОПиУ. Его можно восстановить.${dirty ? ' Несохранённые правки будут потеряны.' : ''}`}
                    confirmLabel="Переместить в удалённые"
                    busyLabel="Удаляю…"
                    confirmClass="btn-danger"
                    onConfirm={() => api.remove(saved.id).then(() => leave(ROUTES.list, 'Документ ОПиУ перемещён в «Удалённые».'))}
                    onClose={() => setDeleting(false)}
                />
            )}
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
