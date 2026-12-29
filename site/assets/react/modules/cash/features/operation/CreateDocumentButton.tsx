import type { Card } from './operation.api';

export interface CreateDocumentButtonProps {
    /** Решение сервера; null — действие не показывается. */
    action: Card['actions']['create_document'];
    busy: boolean;
    /** Несохранённые правки: документ создался бы по прежним данным. */
    dirty?: boolean;
    onClick: () => void;
}

export function CreateDocumentButton({ action, busy, dirty = false, onClick }: CreateDocumentButtonProps): JSX.Element | null {
    if (action === null) {
        return null;
    }
    const reason = dirty ? 'Сначала сохраните изменения операции' : action.reason;

    return <button type="button" className="btn dds-op__btn" disabled={busy || dirty || !action.allowed} title={reason ?? undefined} onClick={onClick}>Создать документ ОПиУ</button>;
}
