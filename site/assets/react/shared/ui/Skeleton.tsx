import styles from './Skeleton.module.css';
import { cn } from '../lib/cn';

/** Одна полоса-заглушка; `width` — доля строки. */
export function SkeletonBar({ width = 'full' }: { width?: 'full' | 'medium' | 'short' }): JSX.Element {
    return <span className={cn(styles.bar, width === 'medium' && styles.medium, width === 'short' && styles.short)} />;
}

export interface TableSkeletonProps {
    /** Что грузится — для экранного диктора: «Загружаю правила». */
    label: string;
    /** Заголовки колонок: шапка та же, что у готовой таблицы, — при подмене ничего не прыгает. */
    columns: readonly string[];
    rows?: number;
    className?: string;
}

/**
 * Скелет таблицы на время первой загрузки: настоящая шапка и серые строки той же геометрии.
 * `role="status"` с подписью читается диктором один раз; сами полосы от него скрыты.
 */
export function TableSkeleton({ label, columns, rows = 8, className }: TableSkeletonProps): JSX.Element {
    return (
        <div role="status" aria-busy="true" aria-live="polite" className={className} data-skeleton>
            <span className="visually-hidden">{label}…</span>
            <table className="table card-table table-vcenter mb-0" aria-hidden="true">
                <thead>
                    <tr>{columns.map((column, index) => <th key={index}>{column}</th>)}</tr>
                </thead>
                <tbody>
                    {Array.from({ length: rows }, (_, row) => (
                        <tr key={row} className={styles.row}>
                            {columns.map((_, index) => (
                                <td key={index}><SkeletonBar width={index === 0 ? 'medium' : 'short'} /></td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
