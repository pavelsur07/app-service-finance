import { FieldError } from '@/react/shared/ui/FieldError';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError } from '@/api/client';
import { cn } from '@/react/shared/lib/cn';
import { fieldFailure } from '@/react/shared/lib/fieldFailure';
import type { FieldFailure } from '@/react/shared/lib/fieldFailure';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { Modal } from '@/react/shared/ui/Modal';
import { articleGroups, FIELDS, formOf, isDirty, validate } from './accountForm';
import type { AccountForm, FieldName } from './accountForm';
import { deleteAccount, ROUTES, saveAccount } from './accounts.api';
import type { AccountList, AccountRow } from './accounts.types';

export interface AccountDialogProps {
    /** null — новый счёт. */
    account: AccountRow | null;
    list: AccountList;
    csrfToken: string;
    onSaved: (form: AccountForm) => void;
    onDeleted: (account: AccountRow) => void;
    /** Перечитать список, не закрывая окно: счёт изменили в другой вкладке. */
    onRefresh: () => void;
    onClose: () => void;
}

const NO_FAILURE: FieldFailure<FieldName> = { message: null, fields: {} };
const Required = (): JSX.Element => <span className="vf-docform-req" aria-hidden="true">*</span>;

/** Окно создания и правки счёта. Ошибки — у полей, при отказе введённое остаётся. */
export function AccountDialog({ account, list, csrfToken, onSaved, onDeleted, onRefresh, onClose }: AccountDialogProps): JSX.Element {
    const [draft, setForm] = useState(() => formOf(account));
    const [failure, setFailure] = useState(NO_FAILURE);
    const [refusals, setRefusals] = useState(0);
    const [conflict, setConflict] = useState(false);
    const [saving, setSaving] = useState(false);
    const [step, setStep] = useState<'form' | 'leave' | 'delete'>('form');
    const formRef = useRef<HTMLFormElement>(null);
    const locked = account?.hasPostings ?? false;
    // Движения могли появиться, пока окно открыто: закреплённые поля — всегда из счёта.
    const form: AccountForm = account !== null && locked ? { ...draft, articleId: account.articleId, allowNegative: account.allowNegative } : draft;
    const groups = articleGroups(list.articles);
    const article = list.articles.find((item) => item.id === form.articleId);
    const listed = groups.some((group) => group.options.some((option) => option.id === form.articleId));

    // Фокус на первой ошибке — только после отказа: при правке поля он остаётся у пользователя.
    useEffect(() => {
        if (refusals > 0) {
            formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
        }
    }, [refusals]);
    const refuse = (next: FieldFailure<FieldName>): void => {
        setFailure(next);
        setRefusals((count) => count + 1);
    };

    const patch = (next: Partial<AccountForm>): void => {
        setForm((current) => ({ ...current, ...next }));
        setFailure((current) => ({ message: null, fields: Object.fromEntries(Object.entries(current.fields).filter(([name]) => !(name in next))) }));
    };
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (saving) {
            return;
        }
        const fields = validate(form, account, list.accounts);
        if (Object.keys(fields).length > 0) {
            refuse({ message: null, fields });

            return;
        }
        setSaving(true);
        setConflict(false);
        saveAccount(account?.id ?? null, { ...form, name: form.name.trim(), code: form.code.trim() }, csrfToken).then(
            () => onSaved(form),
            (error: unknown) => {
                setSaving(false);
                setConflict(error instanceof ApiError && error.status === 409);
                refuse(fieldFailure(error, FIELDS, 'Не удалось сохранить счёт. Попробуйте ещё раз.'));
            },
        );
    };
    const attributes = (name: FieldName, control: 'form-control' | 'form-select'): { id: string; className: string; 'aria-invalid': boolean; 'aria-describedby': string | undefined } => {
        const invalid = failure.fields[name] !== undefined;

        return { id: `account-${name}`, className: cn(control, invalid && 'is-invalid'), 'aria-invalid': invalid, 'aria-describedby': invalid ? `account-${name}-error` : undefined };
    };
    const error = (name: FieldName): JSX.Element | false => failure.fields[name] !== undefined && (
        <FieldError id={`account-${name}-error`}>{failure.fields[name]}</FieldError>
    );

    if (step === 'leave') {
        return (
            <ConfirmDialog key="leave" title="Закрыть без сохранения?" text="Введённые изменения будут потеряны." confirmLabel="Закрыть без сохранения" busyLabel="Закрываю…" confirmClass="btn-danger" onConfirm={() => Promise.resolve(onClose())} onClose={() => setStep('form')} />
        );
    }
    if (step === 'delete' && account !== null) {
        return (
            <ConfirmDialog
                key="delete"
                title={`Удалить счёт «${account.name}»?`}
                text="Документы на этот счёт не ссылались. Вернуть удалённый счёт нельзя."
                confirmLabel="Удалить счёт"
                busyLabel="Удаляю…"
                confirmClass="btn-danger"
                onConfirm={() => deleteAccount(account.id, csrfToken).then(() => onDeleted(account))}
                onClose={() => setStep('form')}
            />
        );
    }

    return (
        <Modal
            key="form"
            title={account === null ? 'Новый счёт' : 'Изменить счёт'}
            onClose={() => (isDirty(form, account) ? setStep('leave') : onClose())}
            busy={saving}
            footer={
                <>
                    <button type="button" className="btn" disabled={saving} onClick={() => (isDirty(form, account) ? setStep('leave') : onClose())}>Отмена</button>
                    <button type="submit" form="balance-account-form" className="btn btn-primary" disabled={saving}>{saving ? 'Сохраняю…' : account === null ? 'Создать счёт' : 'Сохранить'}</button>
                </>
            }
        >
            <form id="balance-account-form" ref={formRef} noValidate onSubmit={submit}>
                {failure.message !== null && (
                    <div className="alert alert-danger" role="alert">
                        <div>
                            {failure.message}
                            {conflict && <> <button type="button" className="btn btn-link p-0 align-baseline" onClick={() => { setConflict(false); setFailure(NO_FAILURE); onRefresh(); }}>Обновить список</button></>}
                        </div>
                    </div>
                )}
                <fieldset disabled={saving}>
                    <div className="mb-3">
                        <label className="form-label" htmlFor="account-name">Название<Required /></label>
                        <input {...attributes('name', 'form-control')} type="text" autoComplete="off" maxLength={255} placeholder="Например: счёт в Точке" value={form.name} onChange={(e) => patch({ name: e.target.value })} data-autofocus />
                        {error('name')}
                    </div>
                    <div className="mb-3">
                        {locked ? (
                            <>
                                <div className="form-label">Статья баланса</div>
                                <div className="vf-ac-ro">{article?.path}<i className="ti ti-lock" aria-hidden="true" /></div>
                            </>
                        ) : (
                            <>
                                <label className="form-label" htmlFor="account-articleId">Статья баланса<Required /></label>
                                <select {...attributes('articleId', 'form-select')} value={form.articleId} onChange={(e) => patch({ articleId: e.target.value })}>
                                    <option value="">Выберите статью</option>
                                    {!listed && article !== undefined && <option value={article.id} disabled>{article.path} (в архиве)</option>}
                                    {groups.map((group) => (
                                        <optgroup key={group.label} label={group.label}>
                                            {group.options.map((option) => <option key={option.id} value={option.id}>{option.label}</option>)}
                                        </optgroup>
                                    ))}
                                </select>
                                {error('articleId')}
                            </>
                        )}
                    </div>
                    <div className="mb-3">
                        <label className="form-label" htmlFor="account-code">Код<Required /></label>
                        <input {...attributes('code', 'form-control')} type="text" autoComplete="off" maxLength={64} placeholder="Например: BANK_TOCHKA" value={form.code} onChange={(e) => patch({ code: e.target.value })} />
                        {error('code')}
                        <div className="form-hint">Уникален в компании.</div>
                    </div>
                    {locked ? (
                        <>
                            <div className="vf-ac-ro">{form.allowNegative ? 'Отрицательный остаток разрешён' : 'Отрицательный остаток запрещён'}<i className="ti ti-lock" aria-hidden="true" /></div>
                            <div className="form-hint">По счёту есть движения, поэтому статья и это правило закреплены.</div>
                        </>
                    ) : (
                        <>
                            <label className="form-check mb-0">
                                <input type="checkbox" className="form-check-input" checked={form.allowNegative} onChange={(e) => patch({ allowNegative: e.target.checked })} />
                                <span className="form-check-label">Разрешить отрицательный остаток</span>
                            </label>
                            <div className="form-hint">После первого движения статью и это правило изменить нельзя.</div>
                        </>
                    )}
                </fieldset>
                {account !== null && (
                    <div className="d-flex flex-wrap gap-3 mt-3">
                        <a href={ROUTES.history(account.id)}>История изменений счёта</a>
                        {account.deletable && <button type="button" className="btn btn-link link-danger p-0 ms-auto" disabled={saving} onClick={() => setStep('delete')}>Удалить счёт</button>}
                    </div>
                )}
            </form>
        </Modal>
    );
}
