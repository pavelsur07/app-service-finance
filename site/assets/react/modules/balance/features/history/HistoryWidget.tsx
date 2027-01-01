import { EmptyState } from '@/react/shared/ui/EmptyState';
import { useResource } from '@/react/shared/lib/useResource';
import '../common/extra-screens.css';

export interface HistoryPageProps {
    type: string;
    id: string;
    page: number;
    previous: string;
    next: string;
}

interface History {
    object: { title: string; href: string | null };
    first: number;
    total: number;
    items: {
        id: string;
        time: string;
        author: string;
        action: string;
        changes: { label: string; before: string | null; after: string }[];
    }[];
}

export function HistoryWidget({ type, id, page, previous, next }: HistoryPageProps): JSX.Element {
    const { data, error, reload } = useResource<History>(`/api/balance/history/${type}/${id}?page=${page}`);
    if (error) return <p role="alert">{error} <button className="btn" onClick={reload}>Повторить</button></p>;
    if (!data) return <p role="status">Загрузка…</p>;
    const { object, items, first, total } = data;
    const last = first + items.length - 1;

    return <div className="text-break">
        <h2 className="card-header">{object.href ? <a href={object.href}>{object.title}</a> : object.title}</h2>
        {!items.length && <EmptyState as="p">История пуста.</EmptyState>}
        {items.map(event => <article className="vf-bx-ev" key={event.id}>
            <time>{event.time}</time>
            <div>
                <b>{event.action}</b> · <span className="text-secondary">{event.author}</span>
                {event.changes.length > 0 && <dl className="vf-bx-chg">
                    {event.changes.map(({ label, before, after }, index) => <div key={index}>
                        <dt>{label}</dt>
                        <dd>{before !== null && <><s>{before}</s> → </>}{after}</dd>
                    </div>)}
                </dl>}
            </div>
        </article>)}
        {total > 50 && <nav className="card-footer d-flex gap-2 flex-wrap" aria-label="Страницы истории">
            <span>Показано с {first} по {last} из {total}</span>
            {page > 1 && <a href={previous} aria-label="Назад">Назад</a>}
            {last < total && <a href={next} aria-label="Вперёд">Вперёд</a>}
        </nav>}
    </div>;
}
