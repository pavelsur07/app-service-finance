import { FieldError } from '@/react/shared/ui/FieldError';
import { useEffect, useMemo, useRef, useState } from 'react';
import { currencySymbol } from '@/react/shared/format/amount';
import { cn } from '@/react/shared/lib/cn';
import { creationKey } from '@/react/shared/lib/creationKey';
import { leaveNotice, useArrivedNotice } from '@/react/shared/lib/nextNotice';
import { useLeaveGuard } from '@/react/shared/lib/useLeaveGuard';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { formatShort, withSymbol } from '../common/money';
import { ChecksCard } from './ChecksCard';
import { deleteDocument, loadAccounts, PAGES } from './document.api';
import type { DocumentPageProps } from './document.types';
import { DocumentHead } from './DocumentHead';
import { DocumentLines } from './DocumentLines';
import { checksOf, dateProblem, errorsOf, initialForm, isChanged, KINDS, NEW_KINDS, rulesOf, storedForm, toRequest } from './documentForm';
import type { Attempt, DocumentForm } from './documentForm';
import { PostDialog } from './PostDialog';
import { useDocumentSave } from './useDocumentSave';

type Dialog = { type: 'post' | 'delete' } | { type: 'leave'; href: string } | null;

/** Форма черновика: новый документ и сохранённый — одно состояние, адрес меняется после первого сохранения. */
export function DocumentEditor({ props }: { props: DocumentPageProps }): JSX.Element {
    const { csrfToken, book, document, permissions } = props;
    const [requestKey] = useState(() => document?.requestKey ?? creationKey());
    const [accounts, setAccounts] = useState(props.accounts);
    const [form, setForm] = useState(() => initialForm(props));
    const [stored, setStored] = useState(() => storedForm(props));
    const [attempt, setAttempt] = useState<Attempt>('none');
    const [refusals, setRefusals] = useState(0);
    const [refusal, setRefusal] = useState<string | null>(null);
    const arrived = useArrivedNotice();
    const [notice, setNotice] = useState<Notice | null>(arrived);
    const [dialog, setDialog] = useState<Dialog>(null);
    const [justAdded, setJustAdded] = useState<string | null>(null);
    const [leaving, setLeaving] = useState(false);
    const [awaiting, setAwaiting] = useState(false);
    const summary = useRef<HTMLDivElement>(null);
    const { saved, busy, failure, clearFailure, send } = useDocumentSave({ id: document?.id ?? null, number: document?.number ?? '', version: document?.version ?? null }, csrfToken);

    const rules = useMemo(() => rulesOf({ ...props, accounts }, currencySymbol(book.currency)), [props, accounts, book.currency]);
    const isNew = saved.id === null;
    const opening = form.kind === 'opening';
    const target = document?.target ?? null;
    const dirty = isChanged(form, stored, rules.digits);
    const errors = errorsOf(form, rules, attempt);
    // Неверную дату показываем сразу: она уже введена.
    const dateError = errors.date ?? (form.date === '' ? null : dateProblem(form, rules));
    const allowLeave = useLeaveGuard(dirty, (href) => setDialog({ type: 'leave', href }));
    useReloadOnReturn(leaving);

    // Фокус на сводке — только после отказа: при правке поля он остаётся у пользователя.
    useEffect(() => {
        if (refusals > 0) {
            summary.current?.focus();
        }
    }, [refusals]);
    // Документ создан — обновление страницы должно открыть его, а не пустую форму.
    useEffect(() => {
        if (saved.id !== null) {
            window.history.replaceState(null, '', PAGES.document(saved.id));
        }
    }, [saved.id]);
    // Вернулись из вкладки с новым счётом: список и остатки — свежие, введённое не меняется.
    useEffect(() => {
        if (!awaiting) {
            return undefined;
        }
        const refresh = (): void => {
            setAwaiting(false);
            loadAccounts().then(setAccounts, () => undefined);
        };
        window.addEventListener('focus', refresh);

        return () => window.removeEventListener('focus', refresh);
    }, [awaiting]);

    const patch = (next: Partial<DocumentForm> | ((current: DocumentForm) => Partial<DocumentForm>)): void => {
        setForm((current) => ({ ...current, ...(typeof next === 'function' ? next(current) : next) }));
        setNotice(null);
        setRefusal(null);
        clearFailure();
    };
    const go = (href: string): void => {
        allowLeave();
        setLeaving(true);
        window.location.assign(href);
    };
    const save = async (post: boolean, confirmZero: boolean): Promise<void> => {
        const sent = form;
        const result = await send((version) => toRequest(sent, rules.digits, { requestKey, version, post, confirmZero }));
        if (result === null) {
            return;
        }
        if (result.status === 'posted') {
            allowLeave();
            setLeaving(true);
            leaveNotice('Документ проведён, остатки обновлены.');
            window.location.assign(PAGES.document(result.id));

            return;
        }
        setStored(sent);
        setAttempt('none');
        setRefusal(result.error);
        setNotice(post ? null : { variant: 'success', text: 'Черновик сохранён. Остатки не изменились.' });
    };
    const start = (post: boolean): void => {
        const next: Attempt = post ? 'post' : 'draft';
        setNotice(null);
        if (errorsOf(form, rules, next).summary.length > 0) {
            setAttempt(next);
            setRefusals((count) => count + 1);
        } else if (post) {
            setAttempt('none');
            setDialog({ type: 'post' });
        } else {
            void save(false, false);
        }
    };

    const title = isNew ? (opening ? 'Начальные остатки' : 'Новый документ') : `Документ № ${saved.number}`;
    const targetName = target === null ? '' : (rules.accounts.get(target.accountId)?.name ?? '');
    const disabled = busy || leaving;

    return (
        <>
            <DocumentHead title={title} lead="Черновик не меняет остатки. Они изменятся после проведения." status={isNew ? null : 'draft'} documentId={saved.id} onDelete={() => setDialog({ type: 'delete' })} />
            <NoticeBar notice={notice} onClose={() => setNotice(null)} />
            {failure !== null && (
                <div className="alert alert-danger" role="alert">
                    <div>{failure.text}{failure.conflict && <> <a href={saved.id === null ? PAGES.journal : PAGES.document(saved.id)}>{saved.id === null ? 'Открыть документы' : 'Открыть сохранённый документ'}</a></>}</div>
                </div>
            )}
            {attempt !== 'none' && errors.summary.length > 0 && (
                <div ref={summary} className="alert alert-danger vf-docform-summary" role="alert" tabIndex={-1}>
                    <div className="vf-docform-summary__title">{attempt === 'post' ? 'Документ не проведён — исправьте' : 'Черновик не сохранён — исправьте'}</div>
                    <ul>{errors.summary.map((text) => <li key={text}>{text}</li>)}</ul>
                </div>
            )}
            {refusal !== null && (
                <div className="alert alert-warning vf-df-lock" role="alert">
                    <i className="ti ti-alert-triangle" aria-hidden="true" />
                    <div><strong>Черновик сохранён. Документ не проведён.</strong> {refusal}</div>
                </div>
            )}
            {document !== null && target !== null && (
                <div className="alert alert-info vf-df-lock" role="status">
                    <i className="ti ti-target" aria-hidden="true" />
                    <div><strong>Корректировка счёта «{targetName}» до {withSymbol(formatShort(BigInt(target.balance), rules.digits), rules.symbol)}.</strong> Дата и сумма этого счёта взяты из расчёта. Если остатки с тех пор изменились, <a href={PAGES.target(target.accountId, document.id)}>обновите расчёт</a>.</div>
                </div>
            )}
            <form className="vf-docform-grid vf-docform-grid--aside vf-bd" noValidate onSubmit={(event) => event.preventDefault()}>
                <fieldset className="vf-docform-main" disabled={disabled}>
                    <section className="card vf-docform-section">
                        <div className="card-header"><h2 className="card-title">Основное</h2></div>
                        <div className="card-body vf-docform-fields">
                            <div className="mb-3">
                                <div className="form-label" id="document-kind">Вид документа</div>
                                {isNew && !opening ? (
                                    <div className="vf-seg vf-bd-kind" role="group" aria-labelledby="document-kind">
                                        {NEW_KINDS.map((kind) => <button key={kind} type="button" className={kind === form.kind ? 'active' : undefined} aria-pressed={kind === form.kind} onClick={() => patch({ kind })}>{KINDS[kind]}</button>)}
                                    </div>
                                ) : <div className="vf-bd-static">{KINDS[form.kind]}<i className="ti ti-lock" aria-hidden="true" /></div>}
                                <div className="form-hint">{opening ? 'Первый документ учёта. Проводится один раз.' : isNew ? 'После сохранения вид изменить нельзя.' : 'Вид сохранённого документа не меняется.'}</div>
                            </div>
                            <div className="mb-3">
                                <label className="form-label" htmlFor="document-date">Учётная дата<span className="vf-docform-req" aria-hidden="true">*</span></label>
                                <input id="document-date" type="date" className={cn('form-control', dateError !== null && 'is-invalid')} aria-invalid={dateError !== null} aria-describedby="document-date-hint" min={book.startDate} max={props.today} value={form.date} disabled={opening || target !== null} onChange={(event) => patch({ date: event.target.value })} />
                                {dateError !== null
                                    ? <FieldError id="document-date-hint">{dateError}</FieldError>
                                    : <div id="document-date-hint" className="form-hint">{opening ? 'Равна дате начала учёта — задаётся в настройке.' : target !== null ? 'Дата задана в расчёте остатка.' : 'С этой даты изменятся остатки.'}</div>}
                            </div>
                            <div className="vf-docform-fields__wide">
                                <label className="form-label" htmlFor="document-reason">Основание<span className="vf-docform-req" aria-hidden="true">*</span></label>
                                <textarea id="document-reason" rows={2} className={cn('form-control', errors.reason !== null && 'is-invalid')} aria-invalid={errors.reason !== null} aria-describedby={errors.reason === null ? undefined : 'document-reason-error'} placeholder="Например: поступление товара, накладная № 318" value={form.reason} onChange={(event) => patch({ reason: event.target.value })} />
                                {errors.reason !== null && <FieldError id="document-reason-error">{errors.reason}</FieldError>}
                            </div>
                        </div>
                    </section>
                    <DocumentLines
                        form={form}
                        rules={rules}
                        accounts={accounts}
                        errors={errors.lines}
                        lockedAccountId={target?.accountId ?? null}
                        canCreate={permissions.manage}
                        justAdded={justAdded}
                        onChange={(update) => patch((current) => ({ lines: update(current.lines) }))}
                        onAdd={(line) => { setJustAdded(line.key); patch((current) => ({ lines: [...current.lines, line] })); }}
                        onCreate={() => setAwaiting(true)}
                    />
                </fieldset>
                <aside className="vf-docform-aside"><ChecksCard checks={checksOf(form, rules, attempt)} refused={refusal !== null} /></aside>
                <div className="vf-docform-footer vf-df-footer vf-bd-footer">
                    <span className={cn('vf-docform-footer__state', dirty && 'is-dirty')}>
                        {dirty ? 'Есть несохранённые изменения' : !isNew ? 'Изменения сохранены' : opening ? 'Документ ещё не сохранён' : 'Можно сохранить черновик и продолжить позже'}
                        {!permissions.post && ' · проводит сотрудник с правом «Проведение»'}
                    </span>
                    <div className="btn-list">
                        <button type="button" className="btn" disabled={disabled} onClick={() => (dirty ? setDialog({ type: 'leave', href: PAGES.journal }) : go(PAGES.journal))}>Отмена</button>
                        <button type="button" className={cn('btn', !permissions.post && 'btn-primary')} disabled={disabled || (!dirty && !isNew)} onClick={() => start(false)}>{busy && dialog === null ? 'Сохраняю…' : 'Сохранить черновик'}</button>
                        {permissions.post && <button type="button" className="btn btn-primary" disabled={disabled} onClick={() => start(true)}>{dirty || isNew ? 'Сохранить и провести' : 'Провести'}</button>}
                    </div>
                </div>
            </form>
            {dialog?.type === 'post' && <PostDialog form={form} rules={rules} onConfirm={(confirmZero) => save(true, confirmZero)} onClose={() => setDialog(null)} />}
            {dialog?.type === 'delete' && saved.id !== null && saved.version !== null && (
                <DeleteDialog id={saved.id} version={saved.version} csrfToken={csrfToken} onDone={() => go(PAGES.journal)} onClose={() => setDialog(null)} />
            )}
            {dialog?.type === 'leave' && (
                <ConfirmDialog
                    title="Уйти без сохранения?"
                    text="Изменения в документе пропадут."
                    confirmLabel="Уйти без сохранения"
                    busyLabel="Ухожу…"
                    confirmClass="btn-danger"
                    onConfirm={() => { go(dialog.href); return Promise.resolve(); }}
                    onClose={() => setDialog(null)}
                />
            )}
        </>
    );
}

function DeleteDialog({ id, version, csrfToken, onDone, onClose }: { id: string; version: number; csrfToken: string; onDone: () => void; onClose: () => void }): JSX.Element {
    return (
        <ConfirmDialog
            title="Удалить черновик?"
            text="Черновик исчезнет из списка документов. Остатки не изменятся."
            confirmLabel="Удалить"
            busyLabel="Удаляю…"
            confirmClass="btn-danger"
            onConfirm={() => deleteDocument(id, version, csrfToken).then(onDone)}
            onClose={onClose}
        />
    );
}
