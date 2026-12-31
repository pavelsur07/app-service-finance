import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import type { TreeItem, TreeRow } from './tree';

export interface CategoryNameCellProps<T extends TreeItem> {
    row: TreeRow<T>;
    /** При поиске ветки раскрыты до совпавших статей, сворачивать нечего. */
    searching: boolean;
    /** null — строка без своей карточки. */
    href: string | null;
    /** Подсказка у числа вложенных; null — число не показывать. */
    countTitle?: string | null;
    onToggle: () => void;
    /** Метки и подписи после названия. */
    children?: ReactNode;
}

/** Первая колонка дерева: отступ, кнопка раскрытия, ссылка на карточку и число вложенных. */
export function CategoryNameCell<T extends TreeItem>({ row, searching, href, countTitle = 'Вложенных статей', onToggle, children }: CategoryNameCellProps<T>): JSX.Element {
    const { item } = row;

    return (
        <td>
            <div className="vf-cat-cell" style={{ paddingLeft: 12 + row.depth * 24 }}>
                {row.childCount > 0 && !searching ? (
                    <button type="button" className="vf-cat-toggle" aria-expanded={row.open} aria-label={`${row.open ? 'Свернуть' : 'Развернуть'} ${item.name}`} onClick={onToggle}>
                        <i className={cn('ti ti-chevron-right vf-cat-chev', row.open && 'is-open')} aria-hidden="true" />
                    </button>
                ) : <span className="vf-cat-toggle" aria-hidden="true" />}
                <div className="vf-cat-main">
                    {href === null ? <span className="vf-cat-name">{item.name}</span> : <a className="vf-cat-name" href={href}>{item.name}</a>}
                    {row.childCount > 0 && countTitle !== null && <span className="vf-cat-count" title={countTitle}>{row.childCount}</span>}
                    {children}
                </div>
            </div>
        </td>
    );
}
