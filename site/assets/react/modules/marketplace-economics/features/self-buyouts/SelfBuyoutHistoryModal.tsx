import { useEffect, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';
import { Modal } from '@/react/shared/ui/Modal';
import { day } from './format';
import { historyAction, historyChanges, listingTitle } from './selfBuyouts';
import type { SelfBuyoutHistory, SelfBuyoutHistoryPage } from './self-buyouts.types';

const PER_PAGE = 50;

export interface SelfBuyoutHistoryModalProps {
    /** GET журнала: `?page&limit`. */
    href: string;
    channelLabels: Readonly<Record<string, string>>;
    onClose: () => void;
}

/** Когда изменено: 21.12.2026 18:05 по часам браузера. */
function moment(value: string): string {
    const date = new Date(value);

    return Number.isNaN(date.getTime()) ? value : date.toLocaleString('ru-RU', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

/** Склейка страниц: новые записи между запросами сдвигают смещение — повтор по id не дублируем. */
function mergeById(prev: SelfBuyoutHistory[], next: readonly SelfBuyoutHistory[]): SelfBuyoutHistory[] {
    const seen = new Set(prev.map((entry) => entry.id));

    return [...prev, ...next.filter((entry) => !seen.has(entry.id))];
}

/** Журнал изменений отметок самовыкупа: кто, когда и что изменил; новые сверху, дальше — «Показать ещё». */
export function SelfBuyoutHistoryModal({ href, channelLabels, onClose }: SelfBuyoutHistoryModalProps): JSX.Element {
    const [items, setItems] = useState<SelfBuyoutHistory[]>([]);
    const [total, setTotal] = useState<number | null>(null);
    const [page, setPage] = useState(1);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [retry, setRetry] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        apiFetch<SelfBuyoutHistoryPage>(`${href}?${new URLSearchParams({ page: String(page), limit: String(PER_PAGE) }).toString()}`, { signal: controller.signal }).then(
            (data) => {
                setItems((prev) => (page === 1 ? data.items : mergeById(prev, data.items)));
                setTotal(data.total);
                setError(null);
                setLoading(false);
            },
            (e: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }
                setError(e instanceof ApiError ? e.message : 'Не удалось загрузить журнал.');
                setLoading(false);
            },
        );

        return () => controller.abort();
    }, [href, page, retry]);

    return (
        <Modal title="Журнал изменений" onClose={onClose} scrollable footer={<button type="button" className="btn" onClick={onClose}>Закрыть</button>}>
            {error !== null && (
                <div className="alert alert-danger d-flex align-items-center justify-content-between gap-2" role="alert">
                    <span>{error}</span>
                    <button type="button" className="btn btn-sm" disabled={loading} onClick={() => setRetry((n) => n + 1)}>Повторить</button>
                </div>
            )}
            {total === null && error === null && <div className="text-secondary" role="status">Загрузка…</div>}
            {total === 0 && <div className="text-secondary">Изменений ещё не было.</div>}
            {items.length > 0 && (
                <ul className="list-unstyled mb-0" aria-busy={loading}>
                    {items.map((entry) => {
                        const { title, meta } = listingTitle(entry.listing, channelLabels);

                        return (
                            <li key={entry.id} className="mb-3">
                                <div className="text-secondary small">
                                    {moment(entry.at)} · {entry.actor ?? 'пользователь не найден'}
                                </div>
                                <div>
                                    <strong>{historyAction(entry)}</strong> — {title}{meta !== '' && <span className="text-secondary"> ({meta})</span>}, {day(entry.date)}
                                </div>
                                <div className="small">{historyChanges(entry)}</div>
                            </li>
                        );
                    })}
                </ul>
            )}
            {total !== null && error === null && items.length < total && (
                <button type="button" className="btn w-100 mt-2" disabled={loading} onClick={() => setPage((p) => p + 1)}>
                    {loading ? 'Загрузка…' : 'Показать ещё'}
                </button>
            )}
        </Modal>
    );
}
