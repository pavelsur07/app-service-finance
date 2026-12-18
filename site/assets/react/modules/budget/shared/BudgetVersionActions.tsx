import { useEffect, useState } from 'react';
import { Modal } from '@/react/shared/ui/Modal';
import { versionUrl } from './budget-routes';
import type { BudgetVersion } from './budget-page.types';
import type { StatusAction } from './version-actions';

interface StatusBadgeProps {
    version: BudgetVersion;
}

export function StatusBadge({ version }: StatusBadgeProps): JSX.Element {
    return (
        <span className={`badge vf-status budget-status budget-status--${version.status}`}>{version.statusLabel}</span>
    );
}

interface ActionMenuItemProps {
    label: string;
    reason: string | null;
    onClick: () => void;
}

export function ActionMenuItem({ label, reason, onClick }: ActionMenuItemProps): JSX.Element {
    return (
        <button
            type="button"
            role="menuitem"
            className={`dropdown-item${reason ? ' disabled vf-menu-item--reason' : ''}`}
            disabled={reason !== null}
            aria-disabled={reason !== null}
            onClick={onClick}
        >
            {label}
            {reason && <span className="vf-menu-item__reason">{reason}</span>}
        </button>
    );
}

interface StatusDialogProps {
    version: BudgetVersion;
    action: StatusAction;
    token: string;
    blockedReason?: string | null;
    onClose: () => void;
}

/** Нативная POST-форма сохраняет существующий CSRF, редирект и flash-сообщения. */
export function StatusDialog({ version, action, token, blockedReason, onClose }: StatusDialogProps): JSX.Element {
    const [busy, setBusy] = useState(false);
    useEffect(() => {
        const reset = (): void => setBusy(false);
        window.addEventListener('pageshow', reset);
        return () => window.removeEventListener('pageshow', reset);
    }, []);
    return (
        <Modal
            title={action.title}
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>
                        Отмена
                    </button>
                    <button
                        type="submit"
                        form="budget-status-form"
                        className="btn btn-primary"
                        disabled={busy || Boolean(blockedReason)}
                        data-autofocus
                    >
                        {action.label}
                    </button>
                </>
            }
        >
            <p className="mb-0 text-secondary">{action.text}</p>
            {blockedReason && (
                <div className="alert alert-info mt-3 mb-0" role="status">
                    {blockedReason}
                </div>
            )}
            <form
                id="budget-status-form"
                method="post"
                action={`${versionUrl(version.id)}/status/${action.target}`}
                onSubmit={(event) => {
                    if (busy || blockedReason) event.preventDefault();
                    else setBusy(true);
                }}
            >
                <input type="hidden" name="_token" value={token} />
            </form>
        </Modal>
    );
}
