import { FieldError } from '@/react/shared/ui/FieldError';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { ApiError, apiFetch } from '@/api/client';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { ActionMenuItem, StatusBadge, StatusDialog } from '../../shared/BudgetVersionActions';
import { archiveAction, READ_ONLY_HINT, statusAction } from '../../shared/version-actions';
import type { StatusAction } from '../../shared/version-actions';
import type { VersionPageProps } from '../../shared/budget-page.types';
import { yearUrl } from '../../shared/budget-routes';

interface BudgetVersionHeaderProps {
    data: VersionPageProps;
    name: string;
    onRename: (name: string) => void;
    saveIndicator: ReactNode;
    helpers: ReactNode;
    exportUrl: string;
    pending: boolean;
    locked: boolean;
}

export function BudgetVersionHeader({
    data,
    name,
    onRename,
    saveIndicator,
    helpers,
    exportUrl,
    pending,
    locked,
}: BudgetVersionHeaderProps): JSX.Element {
    const version = { ...data.version, name };
    const { canWrite, isOwner, editable, year } = data;
    const [draft, setDraft] = useState<string | null>(null);
    const [error, setError] = useState('');
    const [saving, setSaving] = useState(false);
    const [confirmation, setConfirmation] = useState<StatusAction | null>(null);
    const renameButton = useRef<HTMLButtonElement>(null);
    const input = useRef<HTMLInputElement>(null);
    const editing = draft !== null;
    useEffect(() => {
        if (editing) {
            input.current?.focus();
            input.current?.select();
        }
    }, [editing]);
    const close = (): void => {
        setDraft(null);
        setError('');
        requestAnimationFrame(() => renameButton.current?.focus());
    };
    const rename = async (): Promise<void> => {
        if (saving || draft === null) return;
        if (!draft.trim()) {
            setError('Введите название варианта');
            return;
        }
        if (draft.trim() === name) {
            close();
            return;
        }
        setSaving(true);
        setError('');
        try {
            const result = await apiFetch<{ name?: unknown } | null>(data.renameUrl, {
                method: 'POST',
                csrfToken: data.csrfToken,
                body: { name: draft },
            });
            if (typeof result?.name !== 'string') {
                setError('Сервер вернул неожиданный ответ.');
                return;
            }
            onRename(result.name);
            document.title = `${result.name} — бюджет ${year}`;
            close();
        } catch (e) {
            setError(e instanceof ApiError ? e.message : 'Не удалось сохранить название.');
        } finally {
            setSaving(false);
        }
    };
    const action = statusAction(version, canWrite, isOwner);
    const archive = archiveAction(version, canWrite);
    const pendingReason = locked
        ? 'Обновите страницу для смены статуса'
        : pending
          ? 'Дождитесь сохранения ячеек бюджета'
          : null;
    const statusReason = action.reason ?? pendingReason;
    return (
        <>
            <div className="vf-ops-head budget-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">
                                <a href={yearUrl(year)}>Бюджет ОПиУ</a>
                            </li>
                            <li className="breadcrumb-item">
                                <a href={yearUrl(year)}>{year}</a>
                            </li>
                            <li className="breadcrumb-item active" aria-current="page">
                                {name}
                            </li>
                        </ol>
                    </nav>
                    <div className="budget-title">
                        {draft === null ? (
                            <>
                                <h1 className="budget-title__name">{name}</h1>
                                {editable && canWrite && (
                                    <button
                                        type="button"
                                        className="btn btn-ghost-secondary btn-icon btn-sm"
                                        ref={renameButton}
                                        aria-label="Переименовать вариант"
                                        onClick={() => setDraft(name)}
                                    >
                                        <i className="ti ti-pencil" aria-hidden="true" />
                                    </button>
                                )}
                            </>
                        ) : (
                            <form
                                className="budget-title__form"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    void rename();
                                }}
                            >
                                <input
                                    ref={input}
                                    aria-label="Название варианта"
                                    aria-describedby="budget-rename-help budget-rename-error"
                                    maxLength={120}
                                    className={`form-control${error ? ' is-invalid' : ''}`}
                                    value={draft}
                                    disabled={saving}
                                    onChange={(event) => {
                                        setDraft(event.target.value);
                                        setError('');
                                    }}
                                    onKeyDown={(event) => {
                                        if (event.key === 'Escape' && !saving) {
                                            event.preventDefault();
                                            close();
                                        }
                                    }}
                                />
                                <div className="d-flex gap-1 mt-1">
                                    <button type="submit" className="btn btn-sm btn-primary" disabled={saving}>
                                        {saving ? 'Сохраняю…' : 'Сохранить'}
                                    </button>
                                    <button type="button" className="btn btn-sm" disabled={saving} onClick={close}>
                                        Отмена
                                    </button>
                                </div>
                                <div className="budget-title__help" id="budget-rename-help">
                                    Enter — сохранить, Esc — отмена
                                </div>
                                <FieldError role="alert" id="budget-rename-error">
                                    {error}
                                </FieldError>
                            </form>
                        )}
                        <StatusBadge version={version} />
                    </div>
                </div>
                <div className="budget-head__side d-print-none">
                    <div className="budget-head-actions">
                        {saveIndicator}
                        <button
                            type="button"
                            className={`btn${version.status === 'draft' ? ' btn-primary' : ''}`}
                            disabled={statusReason !== null}
                            aria-describedby={statusReason ? 'budget-status-reason' : undefined}
                            onClick={() => setConfirmation(action)}
                        >
                            {action.label}
                        </button>
                        {editable && helpers}
                        <DropdownMenu
                            label={<i className="ti ti-dots" aria-hidden="true" />}
                            buttonClassName="btn btn-icon"
                            ariaLabel="Ещё действия с вариантом"
                        >
                            {(closeMenu) => (
                                <>
                                    {canWrite ? (
                                        <a
                                            role="menuitem"
                                            className="dropdown-item"
                                            href={`${yearUrl(year)}&copy=${encodeURIComponent(version.id)}`}
                                        >
                                            Копировать
                                        </a>
                                    ) : (
                                        <ActionMenuItem
                                            label="Копировать"
                                            reason={READ_ONLY_HINT}
                                            onClick={() => undefined}
                                        />
                                    )}
                                    <a role="menuitem" className="dropdown-item" href={exportUrl}>
                                        Выгрузить в Excel
                                    </a>
                                    {editable && (
                                        <ActionMenuItem
                                            label={archive.label}
                                            reason={archive.reason ?? pendingReason}
                                            onClick={() => {
                                                closeMenu();
                                                setConfirmation(archive);
                                            }}
                                        />
                                    )}
                                </>
                            )}
                        </DropdownMenu>
                    </div>
                    {statusReason && (
                        <div className="budget-disabled__reason" id="budget-status-reason">
                            {statusReason}
                        </div>
                    )}
                </div>
            </div>
            {version.status === 'approved' && (
                <div className="alert alert-info">
                    Вариант утверждён — изменения недоступны. Чтобы править, верните его в черновик
                    {isOwner ? '' : ' — это может сделать владелец компании'}.
                </div>
            )}
            {version.status === 'archived' && (
                <div className="alert alert-info">Вариант в архиве. Восстановите, чтобы править.</div>
            )}
            {!canWrite && (
                <div className="alert alert-info">
                    У вас доступ только для просмотра: вводить план и менять статус может роль с правом записи в
                    финансах.
                </div>
            )}
            {confirmation !== null && data.statusToken !== null && (
                <StatusDialog
                    version={version}
                    action={confirmation}
                    token={data.statusToken}
                    blockedReason={pendingReason}
                    onClose={() => setConfirmation(null)}
                />
            )}
        </>
    );
}
