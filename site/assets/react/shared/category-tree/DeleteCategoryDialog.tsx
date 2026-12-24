import { useState } from 'react';
import type { ReactNode } from 'react';
import { ApiError } from '@/api/client';
import { Modal } from '@/react/shared/ui/Modal';

export interface DeleteCategoryDialogProps {
    /** Почему удалить нельзя, вместе с названием статьи; null — можно. */
    blocked: string | null;
    /** Куда идти за причиной запрета. */
    exitLinks: readonly { href: string; label: string }[];
    /** Что произойдёт при удалении. */
    children: ReactNode;
    /** Запрос; ошибка показывается в окне, успех закрывает его. */
    onDelete: () => Promise<void>;
    onClose: () => void;
}

/** Удаление статьи: используемую удалить нельзя — окно называет причину и ведёт к ней. */
export function DeleteCategoryDialog({ blocked, exitLinks, children, onDelete, onClose }: DeleteCategoryDialogProps): JSX.Element {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (blocked !== null) {
        return (
            <Modal title="Статью нельзя удалить" onClose={onClose} footer={<button type="button" className="btn" onClick={onClose} data-autofocus>Понятно</button>}>
                <p className="mb-0">{blocked}</p>
                {exitLinks.length > 0 && (
                    <ul className="vf-cat-exits">
                        {exitLinks.map((link) => <li key={link.href}><a href={link.href}>{link.label}</a></li>)}
                    </ul>
                )}
            </Modal>
        );
    }

    const confirm = (): void => {
        setBusy(true);
        setError(null);
        onDelete().then(onClose, (e: unknown) => {
            setBusy(false);
            setError(e instanceof ApiError && e.status !== 0 ? e.message : 'Не удалось удалить статью. Попробуйте ещё раз.');
        });
    };

    return (
        <Modal
            title="Удалить статью?"
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose} data-autofocus>Отмена</button>
                    <button type="button" className="btn btn-danger" disabled={busy} onClick={confirm}>Удалить</button>
                </>
            }
        >
            {children}
            {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{error}</div>}
        </Modal>
    );
}
