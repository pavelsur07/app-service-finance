import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ApiError } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { LoadState } from '@/react/shared/ui/LoadState';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { deleteDocument, LIST_URL, PAGES } from '../document/document.api';
import type { JournalPage, JournalPageProps, JournalRow, JournalUrl } from './journal.types';
import { NO_FILTERS, readUrl, toSearch } from './journalUrl';
import { JournalView } from './JournalView';

export interface JournalWidgetProps extends JournalPageProps {
    /** Место серверной страницы для сообщения над карточкой. */
    noticeSlot: HTMLElement | null;
}

/** Экран «Документы баланса»: отбор и страница — в адресе, после удаления черновика список перечитывается. */
export function JournalWidget({ noticeSlot, ...props }: JournalWidgetProps): JSX.Element {
    const { state: url, navigate, hrefFor } = useUrlState<JournalUrl>(readUrl, toSearch);
    const search = toSearch(url);
    const resource = useResource<JournalPage>(LIST_URL + search);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [deleting, setDeleting] = useState<JournalRow | null>(null);
    const rootRef = useRef<HTMLDivElement>(null);

    // Окно относится к странице, на которой его открыли.
    useEffect(() => setDeleting(null), [search]);

    // Страница за концом списка: сервер вернул последнюю — адрес показывает её же.
    const { data, dataUrl, loading } = resource;
    const fresh = !loading && dataUrl === LIST_URL + search;
    useEffect(() => {
        if (fresh && data !== null && data.page !== url.page) {
            navigate({ ...url, page: data.page }, true);
        }
    }, [data, fresh, url, navigate]);

    const go = (next: Partial<JournalUrl>): void => {
        setNotice(null);
        navigate({ ...url, page: 1, ...next });
    };

    const remove = (row: JournalRow): Promise<void> => deleteDocument(row.id, row.version, props.csrfToken).then(
        () => {
            setNotice({ variant: 'success', text: `Черновик № ${row.number} удалён. Остатки не изменились.` });
            resource.reload();
        },
        (error: unknown) => {
            // Документ уже изменили, провели или удалили: причина — над списком, список перечитывается.
            if (!(error instanceof ApiError) || (error.status !== 409 && error.status !== 404)) {
                throw error;
            }
            setNotice({ variant: 'danger', text: `Черновик № ${row.number} не удалён. ${error.message}` });
            resource.reload();
        },
    );

    return (
        <div ref={rootRef}>
            {noticeSlot !== null && createPortal(<NoticeBar notice={notice} onClose={() => setNotice(null)} />, noticeSlot)}
            <LoadState
                resource={resource}
                inCard
                resetHref={PAGES.journal}
                notFound={{ href: PAGES.journal, label: 'Обновить страницу' }}
                skeleton={<TableSkeleton label="Загружаю документы" columns={['Документ', 'Основание', 'Сумма', 'Статус']} />}
            >
                {(journal) => (
                    <JournalView
                        {...props}
                        journal={journal}
                        fresh={fresh}
                        url={url}
                        onFilters={(next) => go({ filters: { ...url.filters, ...next } })}
                        onReset={() => go({ filters: NO_FILTERS })}
                        onStatus={(status) => go({ status })}
                        pageHref={(page) => hrefFor({ ...url, page })}
                        onPage={(page) => {
                            go({ page });
                            rootRef.current?.scrollIntoView({ block: 'start' });
                        }}
                        onDelete={(row) => { setNotice(null); setDeleting(row); }}
                    />
                )}
            </LoadState>
            {deleting !== null && (
                <ConfirmDialog
                    title={`Удалить черновик № ${deleting.number}?`}
                    text="Черновик исчезнет из списка. Остатки не изменятся."
                    confirmLabel="Удалить"
                    busyLabel="Удаляю…"
                    confirmClass="btn-danger"
                    onConfirm={() => remove(deleting)}
                    onClose={() => setDeleting(null)}
                />
            )}
        </div>
    );
}
