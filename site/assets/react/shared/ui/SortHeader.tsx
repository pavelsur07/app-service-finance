import type { CSSProperties, ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import type { SortDir } from './sort';
import styles from './cellButton.module.css';

export interface SortHeaderProps {
    /** Таблица отсортирована по этой колонке. */
    active: boolean;
    dir: SortDir;
    onSort: () => void;
    children: ReactNode;
    className?: string;
    style?: CSSProperties;
    title?: string;
    /** Двухуровневая шапка: колонка без группы занимает обе строки. */
    rowSpan?: number;
    /** `false` — для копии шапки: вторая остановка Tab на той же колонке не нужна. */
    focusable?: boolean;
}

/** Заголовок колонки с сортировкой, которой нет в адресе. Есть адрес — `SortLink`. */
export function SortHeader({ active, dir, onSort, children, className, style, title, rowSpan, focusable = true }: SortHeaderProps): JSX.Element {
    return (
        <th
            className={cn(styles.cell, className)}
            style={style}
            title={title}
            rowSpan={rowSpan}
            aria-sort={active ? (dir === 'asc' ? 'ascending' : 'descending') : undefined}
        >
            <button type="button" className={styles.button} tabIndex={focusable ? undefined : -1} onClick={onSort}>
                {children}
                {active && <i className={`ti ti-chevron-${dir === 'asc' ? 'up' : 'down'} ms-1`} aria-hidden="true" />}
            </button>
        </th>
    );
}
