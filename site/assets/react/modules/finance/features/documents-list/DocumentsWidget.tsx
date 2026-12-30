import { useState } from 'react';
import { useNextNotice } from '@/react/shared/lib/nextNotice';
import { Modal } from '@/react/shared/ui/Modal';
import { mutateDocument } from './documents.api';
import type { DocumentRow, DocumentsPageProps } from './documents.types';
import { DocumentsView } from './DocumentsView';
import { useDocuments } from './useDocuments';

interface Mutation { row: DocumentRow; restore: boolean }
interface Notice { text: string; variant: 'success' | 'danger' }

function deleteLabel(row: DocumentRow): string {
    const label = row.number ? `№ ${row.number}` : row.description || 'Выбранный документ';
    const characters = Array.from(label);

    return characters.length > 80 ? `${characters.slice(0, 80).join('')}…` : label;
}

export function DocumentsWidget({ tab, canWrite, csrfToken }: DocumentsPageProps): JSX.Element {
    const list = useDocuments(tab);
    const [mutation, setMutation] = useState<Mutation | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    // Сообщение страницы документа: «создан», «сохранён», «перемещён в удалённые».
    const left = useNextNotice();
    const [notice, setNotice] = useState<Notice | null>(left === null ? null : { text: left, variant: 'success' });
    const select = (row: DocumentRow, restore: boolean): void => { setError(null); setMutation({ row, restore }); };
    const close = (): void => { setError(null); setMutation(null); };
    const confirm = async (): Promise<void> => {
        if (mutation === null || busy) return;
        setBusy(true);
        setError(null);
        try {
            await mutateDocument(mutation.row.documentId, mutation.restore, csrfToken);
            setNotice({ text: mutation.restore ? 'Документ восстановлен' : 'Документ перемещён в удалённые', variant: 'success' });
            close();
            list.reload();
        } catch (reason) {
            setError(reason instanceof Error ? reason.message : 'Не удалось изменить документ');
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <DocumentsView tab={tab} canWrite={canWrite} state={list.state} choices={list.choices} data={list.data} loading={list.loading} error={list.error} notice={notice} onDismissNotice={() => setNotice(null)} hrefFor={list.hrefFor} onChange={list.navigate} onRetry={list.reload} onCounterpartyPicked={list.rememberCounterparty} onDelete={(row) => select(row, false)} onRestore={(row) => select(row, true)} />
            {mutation !== null && <Modal title={mutation.restore ? 'Восстановить документ ОПиУ?' : 'Удалить документ ОПиУ?'} onClose={close} busy={busy} footer={<>
                <button type="button" className="btn" onClick={close} disabled={busy}>Отмена</button>
                <button type="button" className={mutation.restore ? 'btn btn-primary' : 'btn btn-danger'} disabled={busy} onClick={() => { void confirm(); }}>{mutation.restore ? 'Восстановить' : 'Переместить в удалённые'}</button>
            </>}>
                Документ «<strong className="text-break">{deleteLabel(mutation.row)}</strong>» со всеми операциями {mutation.restore ? 'вернётся в список.' : 'будет перемещён в раздел «Удалённые». Его можно будет восстановить.'}
                {error !== null && <div className="alert alert-danger mt-3" role="alert">{error}</div>}
            </Modal>}
        </>
    );
}
