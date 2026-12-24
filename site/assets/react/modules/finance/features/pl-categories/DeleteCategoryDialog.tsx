import { useState } from 'react';
import { ApiError } from '@/api/client';
import { Modal } from '@/react/shared/ui/Modal';
import type { Category } from './plCategories.types';

export interface DeleteCategoryDialogProps {
    item: Category;
    /** Запрос; ошибка показывается в окне, успех закрывает его. */
    onDelete: () => Promise<void>;
    onClose: () => void;
}

/** Удаление статьи: используемую удалить нельзя — окно называет причину и ведёт к ней. */
export function DeleteCategoryDialog({ item, onDelete, onClose }: DeleteCategoryDialogProps): JSX.Element {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (item.blockedReason !== null) {
        return (
            <Modal title="Статью нельзя удалить" onClose={onClose} footer={<button type="button" className="btn" onClick={onClose} data-autofocus>Понятно</button>}>
                <p className="mb-0">«{item.name}» используется: {item.blockedReason}</p>
                {item.exitLinks.length > 0 && (
                    <ul className="vf-pl-exits">
                        {item.exitLinks.map((link) => <li key={link.href}><a href={link.href}>{link.label}</a></li>)}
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
            <p className="mb-0">«{item.name}» будет удалена без возможности восстановления. Её суммы в отчёте перейдут в «Без категории».</p>
            {item.usedInFormulas.length > 0 && (
                <p className="vf-pl-warn mt-3 mb-0">
                    Код {item.code} используется в формулах: {item.usedInFormulas.map((name) => `«${name}»`).join(', ')}. После удаления там появится неизвестный код.
                </p>
            )}
            {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{error}</div>}
        </Modal>
    );
}
