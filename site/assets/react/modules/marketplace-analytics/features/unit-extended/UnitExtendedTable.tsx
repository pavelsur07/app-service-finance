import React, { useState, useMemo, useEffect, useRef, useCallback } from 'react';
import { createPortal } from 'react-dom';
import type { AbcClass, BuyoutColumns, ListingTag, UnallocatedCosts, UnitExtendedItem, UnitExtendedTotals } from './unitExtended.types';
import CostsBreakdown from './CostsBreakdown';
import SppAmount from './SppAmount';
import { formatMoney, formatQty } from '@/react/shared/format/number';
import { useFixedHeader } from './useFixedHeader';
import { cn } from '@/react/shared/lib/cn';
import { SortHeader } from '@/react/shared/ui/SortHeader';
import styles from './UnitExtendedTable.module.css';

type SortField =
    | keyof BuyoutColumns
    | 'sku'
    | 'title'
    | 'sellerArticle'
    | 'tags'
    | 'abcRevenue'
    | 'abcProfit'
    | 'revenue'
    | 'quantity'
    | 'averageCheckRub'
    | 'returnsTotal'
    | 'returnsQuantity'
    | 'revenueWithSpp'
    | 'vat'
    | 'costPriceTotal'
    | 'costPriceSold'
    | 'costPriceReturns'
    | 'costPriceUnit'
    | 'stockQty'
    | 'stockCapitalRub'
    | 'commission'
    | 'commissionAverageRub'
    | 'adSpend'
    | 'cacRub'
    | 'drrPercent'
    | 'logistics'
    | 'otherCosts'
    | 'totalCosts'
    | 'profitUnit'
    | 'profit'
    | 'marginPercent'
    | 'roiPercent';

type SortDir = 'asc' | 'desc';

interface UnitExtendedTableProps {
    items: UnitExtendedItem[];
    totals: UnitExtendedTotals | null;
    unallocated: UnallocatedCosts | null;
    isLoading: boolean;
    emptyMessage?: string;
    selectedTagIds: string[];
    onToggleTag: (tagId: string) => void;
}

type ExpandedType = 'other' | 'all' | 'buyout';

/** Группа расшифровки с составом расходов на самовыкупы (UnitExtendedQuery). */
const BUYOUT_EXPENSE_GROUP = 'Самовыкупы · Расходы';

/** Ключ раскрытия строки «Не распределено по товарам» — не пересекается с UUID листингов. */
const UNALLOCATED_KEY = '__unallocated__';

interface ExpandedState {
    listingId: string;
    type: ExpandedType;
}

interface FloatingScrollbarStyle {
    left: string;
    width: string;
}

function isHorizontallyScrollable(node: HTMLElement | null): boolean {
    return Boolean(node && node.scrollWidth > node.clientWidth + 1);
}

function resolveScrollContainer(wrapper: HTMLDivElement | null): HTMLElement | null {
    if (!wrapper) return null;
    if (isHorizontallyScrollable(wrapper)) return wrapper;
    let current: HTMLElement | null = wrapper.parentElement;
    while (current !== null) {
        if (current === document.body || current === document.documentElement) {
            break;
        }
        if (isHorizontallyScrollable(current)) {
            return current;
        }
        current = current.parentElement;
    }
    return wrapper;
}

const HEADERS: { field: SortField; label: React.ReactNode; align?: string; tooltip?: string; className?: string }[] = [
    { field: 'sku', label: 'SKU' },
    { field: 'title', label: 'Наименование' },
    { field: 'sellerArticle', label: 'Артикул' },
    { field: 'tags', label: 'Теги', className: styles.tags },
    { field: 'abcRevenue', label: 'ABC выр.', align: 'text-center', tooltip: 'ABC по нетто-выручке (выручка − возвраты): A — первые 80% выручки, B — следующие 15%, C — остальные 5% и товары без выручки' },
    { field: 'abcProfit', label: 'ABC приб.', align: 'text-center', tooltip: 'ABC по прибыли: A — первые 80% прибыли, B — следующие 15%, C — остальные 5%, D — убыток (прибыль ≤ 0)' },
    { field: 'revenue', label: 'Выручка', align: 'text-end' },
    { field: 'quantity', label: 'Кол-во', align: 'text-end' },
    { field: 'averageCheckRub', label: 'Сред. чек', align: 'text-end', tooltip: 'Средний чек: (выручка − возвраты) / (продано − возвращено, шт.)' },
    { field: 'returnsTotal', label: 'Возвраты', align: 'text-end' },
    { field: 'returnsQuantity', label: 'Кол-во', align: 'text-end', tooltip: 'Возвращено, шт.' },
    { field: 'revenueWithSpp', label: 'Выручка с СПП', align: 'text-end', tooltip: 'Продажи − возвраты по цене с СПП (цена покупателя) — база НДС' },
    { field: 'vat', label: 'НДС', align: 'text-end', tooltip: 'Начисленный НДС без вычетов: выручка с СПП × ставка / (100 + ставка). Ставка — из налогового профиля компании на месяц операции' },
    { field: 'costPriceTotal', label: 'Себестоимость', align: 'text-end', tooltip: 'Себестоимость продаж за вычетом возвращённой' },
    { field: 'costPriceSold', label: <>Себестоимость<br />продаж</>, align: 'text-end', tooltip: 'Все продажи до возврата себестоимости' },
    { field: 'costPriceReturns', label: <>Возврат себест.:<br />возвраты</>, align: 'text-end', tooltip: 'Себестоимость товаров, возвращённых покупателями' },
    { field: 'costPriceUnit', label: 'Себест. ед.', align: 'text-end' },
    { field: 'stockQty', label: 'Ост. шт.', align: 'text-end' },
    { field: 'stockCapitalRub', label: <>Остаток на МП<br />FBO/FBS/RFBS</>, align: 'text-end' },
    { field: 'commission', label: 'Комиссия', align: 'text-end' },
    { field: 'commissionAverageRub', label: 'Ком. сред.', align: 'text-end' },
    { field: 'adSpend', label: 'Реклама', align: 'text-end', tooltip: 'Рекламные расходы' },
    { field: 'cacRub', label: 'CAC,р', align: 'text-end' },
    { field: 'drrPercent', label: 'ДРР(п) %', align: 'text-end', tooltip: 'Доля рекламных расходов от продаж' },
    { field: 'logistics', label: 'Логистика', align: 'text-end' },
    { field: 'otherCosts', label: 'Прочие затраты', align: 'text-end' },
    { field: 'totalCosts', label: 'Итого затрат', align: 'text-end' },
    { field: 'profitUnit', label: 'Прибыль ед.', align: 'text-end', tooltip: 'Прибыль после НДС на 1 нетто-проданную единицу (продажи − возвраты)' },
    { field: 'profit', label: 'Прибыль', align: 'text-end', tooltip: 'Выручка − возвраты − НДС − себестоимость − итого затрат' },
    { field: 'marginPercent', label: 'Маржа %', align: 'text-end' },
    { field: 'roiPercent', label: 'ROI %', align: 'text-end' },
];

const BUYOUT_HEADERS: { field: keyof BuyoutColumns; label: string; align: string }[] = [
    { field: 'buyoutQty', label: 'Самовыкупы, шт.', align: 'text-end' },
    { field: 'buyoutShare', label: 'Доля самовыкупов, %', align: 'text-end' },
    { field: 'buyoutRevenue', label: 'Выручка самовыкупов', align: 'text-end' },
    { field: 'buyoutCostPrice', label: 'Возврат себестоимости: самовыкупы', align: 'text-end' },
    { field: 'buyoutCommission', label: 'Комиссия самовыкупов', align: 'text-end' },
    { field: 'buyoutLogistics', label: 'Логистика самовыкупов', align: 'text-end' },
    { field: 'buyoutFee', label: 'Вознаграждение', align: 'text-end' },
    { field: 'buyoutLoss', label: 'Потеря товара', align: 'text-end' },
    { field: 'buyoutExpense', label: 'Расходы на самовыкупы', align: 'text-end' },
    { field: 'buyoutUnit', label: 'Стоимость самовыкупа', align: 'text-end' },
    { field: 'promotion', label: 'Продвижение всего', align: 'text-end' },
    { field: 'promotionDrr', label: 'ДРР общий, %', align: 'text-end' },
];

function buyoutCells(row?: BuyoutColumns, details?: { isExpanded: boolean; onToggle: () => void }): React.ReactNode {
    return BUYOUT_HEADERS.map(({ field }) => {
        const value = row?.[field];
        let text = '—';
        if (value != null) {
            if (field === 'buyoutQty') text = formatQty(value);
            else if (field === 'buyoutShare' || field === 'promotionDrr') text = value.toLocaleString('ru-RU') + '%';
            else text = formatMoney(value, 2);
        }
        if (field === 'buyoutExpense' && details && row?.buyoutQty) {
            return (
                <td key={field} className="text-end">
                    <button
                        type="button"
                        className={`btn btn-sm ${details.isExpanded ? 'btn-primary' : 'btn-ghost-primary'} p-1`}
                        onClick={details.onToggle}
                        title="Показать состав расходов на самовыкупы"
                        aria-expanded={details.isExpanded}
                    >
                        {text}
                        <i className={`ti ti-chevron-${details.isExpanded ? 'up' : 'down'} ms-1`} aria-hidden="true" />
                    </button>
                </td>
            );
        }
        return <td key={field} className="text-end">{text}</td>;
    });
}

/** Ключ сортировки по тегам: имена в порядке выдачи API, склеенные как в ячейке и в XLS. */
function tagsSortKey(item: UnitExtendedItem): string {
    return item.tags.map((tag) => tag.name).join(', ');
}

function comparator(a: UnitExtendedItem, b: UnitExtendedItem, field: SortField): number {
    if (field === 'tags') {
        return tagsSortKey(a).localeCompare(tagsSortKey(b), 'ru');
    }
    if (field === 'title') {
        return a.title.localeCompare(b.title, 'ru');
    }
    if (field === 'abcRevenue' || field === 'abcProfit') {
        // Обратный порядок букв: первый клик (desc), как у чисел, ставит лучших — A — сверху.
        return b[field].localeCompare(a[field]);
    }
    if (field === 'sku') {
        return a.sku.localeCompare(b.sku, 'ru');
    }
    if (field === 'sellerArticle') {
        return (a.sellerArticle ?? '').localeCompare(b.sellerArticle ?? '', 'ru');
    }
    const valA = (a[field] as number | null) ?? -Infinity;
    const valB = (b[field] as number | null) ?? -Infinity;
    if (valA === valB) return 0;
    return valA - valB;
}

function marginColor(v: number | null): string {
    if (v === null) return '';
    if (v < 5) return 'text-red';
    if (v <= 15) return 'text-yellow';
    return 'text-green';
}

function roiColor(v: number | null): string {
    return v !== null && v < 0 ? 'text-red' : '';
}

function formatPercent(v: number | null): React.ReactNode {
    if (v === null) return '—';
    return `${v.toFixed(1)}%`;
}

const ABC_BADGE_COLOR: Record<AbcClass, string> = {
    A: 'success',
    B: 'warning',
    C: 'secondary',
    D: 'red',
};

const ABC_TITLE: Record<AbcClass, string> = {
    A: 'Класс A — первые 80%',
    B: 'Класс B — следующие 15%',
    C: 'Класс C — остальные 5% или без вклада',
    D: 'Класс D — убыток',
};

function AbcCell({ value }: { value: AbcClass }): React.ReactElement {
    return (
        <td className="text-center">
            <span className={`badge bg-${ABC_BADGE_COLOR[value]}-lt`} title={ABC_TITLE[value]}>
                {value}
            </span>
        </td>
    );
}

const MAX_VISIBLE_TAGS = 2;
/**
 * Ячейка тегов — 180px. Два коротких имени в неё помещаются, два длинных ужимаются
 * до нечитаемых огрызков («Возвратн…», «З…»), поэтому при длинной паре показываем
 * один целый чип и «+N»: узнать один тег полностью полезнее, чем не узнать два.
 */
const MAX_VISIBLE_TAGS_NAME_LENGTH = 16;

function visibleTagCount(tags: ListingTag[]): number {
    if (tags.length < 2) {
        return tags.length;
    }

    const pairLength = tags[0].name.length + tags[1].name.length;

    return pairLength <= MAX_VISIBLE_TAGS_NAME_LENGTH ? MAX_VISIBLE_TAGS : 1;
}

interface TagCellProps {
    tags: ListingTag[];
    selectedTagIds: string[];
    onToggleTag: (tagId: string) => void;
}

const TagCell: React.FC<TagCellProps> = ({ tags, selectedTagIds, onToggleTag }) => {
    if (tags.length === 0) {
        return <td className={`${styles.tags} text-muted`}>—</td>;
    }

    const visible = tags.slice(0, visibleTagCount(tags));
    const hiddenCount = tags.length - visible.length;

    return (
        <td className={styles.tags} title={tags.map((tag) => tag.name).join(', ')}>
            <div className={styles.tagsList}>
                {visible.map((tag) => {
                    const isActive = selectedTagIds.includes(tag.id);
                    return (
                        <button
                            key={tag.id}
                            type="button"
                            className={cn('tag-chip', styles.tagChip, isActive && styles.active)}
                            aria-pressed={isActive}
                            title={isActive
                                ? `Убрать «${tag.name}» из фильтра`
                                : `Отфильтровать по «${tag.name}»`}
                            onClick={() => onToggleTag(tag.id)}
                        >
                            {tag.name}
                        </button>
                    );
                })}
                {hiddenCount > 0 && (
                    <>
                        <span className="text-muted small" aria-hidden="true">+{hiddenCount}</span>
                        {/* title у td скринридеру недоступен и клавиатурой не берётся —
                            имена скрытых тегов отдаём текстом. */}
                        <span className="visually-hidden">
                            Ещё теги: {tags.slice(visible.length).map((tag) => tag.name).join(', ')}
                        </span>
                    </>
                )}
            </div>
        </td>
    );
};

const UnitExtendedTable: React.FC<UnitExtendedTableProps> = ({
    items,
    totals,
    unallocated,
    isLoading,
    emptyMessage = 'Нет данных за выбранный период',
    selectedTagIds,
    onToggleTag,
}) => {
    const [expandedBuyouts, setExpandedBuyouts] = useState(true);
    const management = totals?.buyoutQty !== undefined;
    const showBuyouts = management && expandedBuyouts;
    const headers: typeof HEADERS = showBuyouts ? [...HEADERS, ...BUYOUT_HEADERS] : HEADERS;
    const [sortField, setSortField] = useState<SortField>('revenue');
    const [sortDir, setSortDir] = useState<SortDir>('desc');
    const [expanded, setExpanded] = useState<ExpandedState | null>(null);
    const { tableWrapperRef: fixedHeaderTableWrapperRef, theadRef, showFixed, columnWidths, scrollLeft, wrapperRect } = useFixedHeader();
    const floatingScrollbarRef = useRef<HTMLDivElement | null>(null);
    const [showFloatingScrollbar, setShowFloatingScrollbar] = useState(false);
    const [floatingScrollbarStyle, setFloatingScrollbarStyle] = useState<FloatingScrollbarStyle>({
        left: '0px',
        width: '0px',
    });
    const isSyncingRef = useRef(false);
    const wrapperNodeRef = useRef<HTMLDivElement | null>(null);
    const scrollContainerRef = useRef<HTMLElement | null>(null);

    const tableWrapperRef = useCallback((node: HTMLDivElement | null) => {
        wrapperNodeRef.current = node;
        fixedHeaderTableWrapperRef(node);
    }, [fixedHeaderTableWrapperRef]);

    const syncFloatingState = useCallback(() => {
        const wrapper = wrapperNodeRef.current;
        const floating = floatingScrollbarRef.current;
        if (!wrapper || !floating) {
            setShowFloatingScrollbar(false);
            return;
        }
        const scrollContainer = scrollContainerRef.current ?? wrapper;
        if (!scrollContainer) {
            setShowFloatingScrollbar(false);
            return;
        }

        const table = wrapper.querySelector(`.${styles.table}`) as HTMLTableElement | null;
        const contentScrollWidth = table?.scrollWidth ?? wrapper.scrollWidth;
        const rect = wrapper.getBoundingClientRect();
        const viewportLeft = Math.max(rect.left, 0);
        const viewportRight = Math.min(rect.right, window.innerWidth);
        const visibleWidth = Math.max(0, viewportRight - viewportLeft);
        if (visibleWidth === 0 || rect.width === 0) {
            setShowFloatingScrollbar(false);
            return;
        }
        const hasHorizontalOverflow = contentScrollWidth > visibleWidth + 1;
        const isTableVisible = rect.top < window.innerHeight && rect.bottom > 0;
        const shouldShow = hasHorizontalOverflow && isTableVisible;

        setShowFloatingScrollbar(shouldShow);
        const left = Math.max(rect.left, 0);
        const right = Math.min(rect.right, window.innerWidth);
        const width = Math.max(0, right - left);
        setFloatingScrollbarStyle({
            left: `${left}px`,
            width: `${width}px`,
        });

        if (floating.scrollLeft !== scrollContainer.scrollLeft) {
            floating.scrollLeft = scrollContainer.scrollLeft;
        }
    }, []);

    const sorted = useMemo(() => {
        const copy = [...items];
        copy.sort((a, b) => {
            const cmp = comparator(a, b, sortField);
            return sortDir === 'asc' ? cmp : -cmp;
        });
        return copy;
    }, [items, sortField, sortDir]);

    const handleSort = (field: SortField) => {
        if (field === sortField) {
            setSortDir((prev) => (prev === 'asc' ? 'desc' : 'asc'));
        } else {
            setSortField(field);
            setSortDir('desc');
        }
    };

    const handleExpandToggle = (listingId: string, type: ExpandedType) => {
        setExpanded((prev) => {
            if (prev && prev.listingId === listingId && prev.type === type) {
                return null;
            }
            return { listingId, type };
        });
    };

    useEffect(() => {
        const wrapper = wrapperNodeRef.current;
        const floating = floatingScrollbarRef.current;
        if (!wrapper || !floating) return;
        const scrollContainer = resolveScrollContainer(wrapper) ?? wrapper;
        scrollContainerRef.current = scrollContainer;
        if (!scrollContainer) return;

        const syncWidths = () => {
            const inner = floating.firstElementChild as HTMLDivElement | null;
            if (!inner) return;
            const table = wrapper.querySelector(`.${styles.table}`) as HTMLTableElement | null;
            const contentScrollWidth = table?.scrollWidth ?? wrapper.scrollWidth;
            inner.style.width = `${contentScrollWidth}px`;
            syncFloatingState();
        };

        const onWrapperScroll = () => {
            if (isSyncingRef.current) return;
            const nextScrollContainer = scrollContainerRef.current ?? scrollContainer;
            if (!nextScrollContainer) return;
            if (floating.scrollLeft !== nextScrollContainer.scrollLeft) {
                isSyncingRef.current = true;
                floating.scrollLeft = nextScrollContainer.scrollLeft;
                isSyncingRef.current = false;
            }
        };

        const onFloatingScroll = () => {
            if (isSyncingRef.current) return;
            const nextScrollContainer = scrollContainerRef.current ?? scrollContainer;
            if (!nextScrollContainer) return;
            if (nextScrollContainer.scrollLeft !== floating.scrollLeft) {
                isSyncingRef.current = true;
                nextScrollContainer.scrollLeft = floating.scrollLeft;
                isSyncingRef.current = false;
            }
        };

        scrollContainer.addEventListener('scroll', onWrapperScroll);
        floating.addEventListener('scroll', onFloatingScroll);
        window.addEventListener('scroll', syncFloatingState, { passive: true });
        window.addEventListener('resize', syncWidths);

        let resizeObserver: ResizeObserver | null = null;
        if (typeof ResizeObserver !== 'undefined') {
            resizeObserver = new ResizeObserver(syncWidths);
            resizeObserver.observe(wrapper);
            if (wrapper.firstElementChild) {
                resizeObserver.observe(wrapper.firstElementChild);
            }
        }

        syncWidths();

        return () => {
            scrollContainer.removeEventListener('scroll', onWrapperScroll);
            floating.removeEventListener('scroll', onFloatingScroll);
            window.removeEventListener('scroll', syncFloatingState);
            window.removeEventListener('resize', syncWidths);
            resizeObserver?.disconnect();
        };
    }, [items, totals, syncFloatingState, showBuyouts]);

    // Renders header row for both the real thead and the portal clone.
    // When `widths` are provided (clone mode), each th gets a fixed pixel width.
    // Frozen columns of the clone are anchored by `.clone` in the CSS module.
    const renderHeaderCells = (widths?: number[]) => {
        const getWidthStyle = (i: number): React.CSSProperties => {
            const w = widths?.[i];
            return w !== undefined ? { width: w, minWidth: w, maxWidth: w } : {};
        };

        const frozenClass = (field: SortField): string => {
            if (field === 'sku') return `${styles.frozen} ${styles.frozenSku}`;
            if (field === 'title') return `${styles.frozen} ${styles.frozenTitle}`;
            return '';
        };

        return (
            <tr>
                {headers.map((h, i) => {
                    return (
                        <SortHeader
                            key={h.field}
                            active={sortField === h.field}
                            dir={sortDir}
                            focusable={widths === undefined}
                            className={cn(h.align, h.className, frozenClass(h.field))}
                            style={getWidthStyle(i)}
                            title={h.tooltip}
                            onSort={() => handleSort(h.field)}
                        >
                            {h.label}
                        </SortHeader>
                    );
                })}
                <th className="text-end" style={getWidthStyle(headers.length)}>
                    Все затраты
                </th>
            </tr>
        );
    };

    if (isLoading) {
        return (
            <div className="d-flex justify-content-center py-4">
                <div className="spinner-border text-primary" role="status">
                    <span className="visually-hidden">Загрузка...</span>
                </div>
            </div>
        );
    }

    if (items.length === 0) {
        return (
            <div className="empty">
                <div className="empty-img">
                    <i className="ti ti-package text-muted fs-1" />
                </div>
                <p className="empty-title">{emptyMessage}</p>
            </div>
        );
    }

    const colCount = headers.length + 1;
    const isUnallocatedExpanded = expanded?.listingId === UNALLOCATED_KEY && expanded?.type === 'all';

    return (
        <>
            
            {management && (
                <div className="px-3 py-2 border-bottom">
                    <button
                        type="button"
                        className="btn btn-sm btn-outline-secondary"
                        aria-expanded={showBuyouts}
                        onClick={() => {
                            if (BUYOUT_HEADERS.some(({ field }) => field === sortField)) {
                                setSortField('revenue');
                                setSortDir('desc');
                            }
                            setExpandedBuyouts(!expandedBuyouts);
                        }}
                    >
                        {showBuyouts ? 'Свернуть' : 'Показать'} колонки самовыкупов
                    </button>
                </div>
            )}
            {showFixed && wrapperRect && createPortal(
                <div style={{
                    position: 'fixed',
                    top: 0,
                    left: wrapperRect.left,
                    width: wrapperRect.width,
                    zIndex: 1050,
                    overflow: 'hidden',
                    background: 'var(--tblr-bg-surface)',
                    borderBottom: '2px solid var(--tblr-border-color)',
                    boxShadow: '0 2px 4px rgba(0,0,0,0.08)',
                }}>
                    <table className={`table table-vcenter card-table ${styles.clone}`} style={{
                        ['--unit-scroll-left' as string]: `${scrollLeft}px`,
                        borderCollapse: 'separate',
                        borderSpacing: 0,
                        width: 'max-content',
                        minWidth: '100%',
                        margin: 0,
                        transform: `translateX(-${scrollLeft}px)`,
                    }}>
                        <thead>
                            {renderHeaderCells(columnWidths)}
                        </thead>
                    </table>
                </div>,
                document.body
            )}

            <div ref={tableWrapperRef} className={styles.scroll}>
                <table className={`table table-vcenter card-table ${styles.table}`}>
                    <thead ref={theadRef}>
                        {renderHeaderCells()}
                    </thead>
                    <tbody>
                        {sorted.map((row) => {
                            const isOtherExpanded = expanded?.listingId === row.listingId && expanded?.type === 'other';
                            const isAllExpanded = expanded?.listingId === row.listingId && expanded?.type === 'all';
                            const isBuyoutExpanded = showBuyouts && !!row.buyoutQty && expanded?.listingId === row.listingId && expanded?.type === 'buyout';

                            return (
                                <React.Fragment key={row.listingId}>
                                    <tr>
                                        <td className={`${styles.frozen} ${styles.frozenSku}`}>
                                            <div className="text-muted small text-truncate">{row.sku || '—'}</div>
                                        </td>
                                        <td className={`${styles.frozen} ${styles.frozenTitle}`}>
                                            <div className="text-truncate">{row.title || '—'}</div>
                                        </td>
                                        <td>
                                            <div className="text-truncate">{row.sellerArticle || '—'}</div>
                                        </td>
                                        <TagCell
                                            tags={row.tags}
                                            selectedTagIds={selectedTagIds}
                                            onToggleTag={onToggleTag}
                                        />
                                        <AbcCell value={row.abcRevenue} />
                                        <AbcCell value={row.abcProfit} />
                                        <td className="text-end">{formatMoney(row.revenue)}</td>
                                        <td className="text-end">{row.quantity.toLocaleString('ru-RU')}</td>
                                        <td className="text-end">{formatMoney(row.averageCheckRub)}</td>
                                        <td className="text-end text-red">{formatMoney(row.returnsTotal)}</td>
                                        <td className="text-end">{row.returnsQuantity.toLocaleString('ru-RU')}</td>
                                        <td className="text-end"><SppAmount value={row.revenueWithSpp} missingRows={row.sppMissingRows} /></td>
                                        <td className="text-end"><SppAmount value={row.vat} missingRows={row.vatMissingRows} /></td>
                                        <td className="text-end">{formatMoney(row.costPriceTotal)}</td>
                                        <td className="text-end">{formatMoney(row.costPriceSold)}</td>
                                        <td className="text-end">{formatMoney(row.costPriceReturns)}</td>
                                        <td className="text-end">{formatMoney(row.costPriceUnit)}</td>
                                        <td className="text-end">{formatQty(row.stockQty)}</td>
                                        <td className="text-end">{formatMoney(row.stockCapitalRub)}</td>
                                        <td className="text-end">{formatMoney(row.commission)}</td>
                                        <td className="text-end">{formatMoney(row.commissionAverageRub)}</td>
                                        <td className="text-end">{formatMoney(row.adSpend)}</td>
                                        <td className="text-end">{formatMoney(row.cacRub)}</td>
                                        <td className="text-end">{formatPercent(row.drrPercent)}</td>
                                        <td className="text-end">{formatMoney(row.logistics)}</td>
                                        <td className="text-end">
                                            <button
                                                type="button"
                                                className={`btn btn-sm ${isOtherExpanded ? 'btn-primary' : 'btn-ghost-primary'} p-1`}
                                                onClick={() => handleExpandToggle(row.listingId, 'other')}
                                                title="Показать детали прочих затрат"
                                                aria-expanded={isOtherExpanded}
                                            >
                                                {formatMoney(row.otherCosts)}
                                                <i className={`ti ti-chevron-${isOtherExpanded ? 'up' : 'down'} ms-1`} />
                                            </button>
                                        </td>
                                        <td className="text-end">{formatMoney(row.totalCosts)}</td>
                                        <td className="text-end">
                                            {row.profitUnit === null ? '—' : (
                                                <span className={row.profitUnit >= 0 ? 'text-green' : 'text-red'}>
                                                    {formatMoney(row.profitUnit)}
                                                </span>
                                            )}
                                        </td>
                                        <td className="text-end">
                                            <span className={row.profit >= 0 ? 'text-green' : 'text-red'}>
                                                {formatMoney(row.profit)}
                                            </span>
                                        </td>
                                        <td className={`text-end ${marginColor(row.marginPercent)}`}>
                                            {formatPercent(row.marginPercent)}
                                        </td>
                                        <td className={`text-end ${roiColor(row.roiPercent)}`}>
                                            {formatPercent(row.roiPercent)}
                                        </td>
                                        {showBuyouts && buyoutCells(row, {
                                            isExpanded: isBuyoutExpanded,
                                            onToggle: () => handleExpandToggle(row.listingId, 'buyout'),
                                        })}
                                        <td className="text-end">
                                            <button
                                                type="button"
                                                className={`btn btn-sm ${isAllExpanded ? 'btn-primary' : 'btn-ghost-secondary'} p-1`}
                                                onClick={() => handleExpandToggle(row.listingId, 'all')}
                                                title="Показать все затраты"
                                                aria-expanded={isAllExpanded}
                                            >
                                                <i className={`ti ti-list-details`} />
                                            </button>
                                        </td>
                                    </tr>
                                    {isOtherExpanded && (
                                        <tr>
                                            <td colSpan={colCount} className="p-0 bg-light">
                                                <CostsBreakdown
                                                    groups={row.otherCostsBreakdown}
                                                    title="Прочие затраты (без комиссии и логистики)"
                                                />
                                            </td>
                                        </tr>
                                    )}
                                    {isBuyoutExpanded && (
                                        <tr>
                                            <td colSpan={colCount} className="p-0 bg-light">
                                                <CostsBreakdown
                                                    groups={row.allCostsBreakdown.filter((group) => group.serviceGroup === BUYOUT_EXPENSE_GROUP)}
                                                    title="Состав расходов на самовыкупы"
                                                    detailed
                                                />
                                            </td>
                                        </tr>
                                    )}
                                    {isAllExpanded && (
                                        <tr>
                                            <td colSpan={colCount} className="p-0 bg-light">
                                                <CostsBreakdown
                                                    groups={row.allCostsBreakdown}
                                                    title="Все затраты по категориям"
                                                />
                                            </td>
                                        </tr>
                                    )}
                                </React.Fragment>
                            );
                        })}
                    </tbody>
                    {totals && (
                        <tfoot>
                            {unallocated && (
                                <>
                                    <tr>
                                        <td className={`${styles.frozen} ${styles.frozenSku}`}>
                                            <span className="d-md-none">Не распре&shy;делено</span>
                                        </td>
                                        <td className={`${styles.frozen} ${styles.frozenTitle}`}>
                                            <span className="d-none d-md-inline">Не распределено по товарам</span>
                                            <div className="text-muted small">
                                                Общие затраты кабинета без привязки к товару
                                            </div>
                                        </td>
                                        <td></td>
                                        <td className={styles.tags}></td>
                                        <td></td>
                                        <td></td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{formatMoney(unallocated.commission)}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{formatMoney(unallocated.adSpend, 2)}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{formatMoney(unallocated.logistics)}</td>
                                        <td className="text-end">{formatMoney(unallocated.otherCosts)}</td>
                                        <td className="text-end">{formatMoney(unallocated.totalCosts)}</td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">
                                            <span className={unallocated.profit >= 0 ? 'text-green' : 'text-red'}>
                                                {formatMoney(unallocated.profit)}
                                            </span>
                                        </td>
                                        <td className="text-end">{'—'}</td>
                                        <td className="text-end">{'—'}</td>
                                        {showBuyouts && buyoutCells()}
                                        <td className="text-end">
                                            <button
                                                type="button"
                                                className={`btn btn-sm ${isUnallocatedExpanded ? 'btn-primary' : 'btn-ghost-secondary'} p-1`}
                                                onClick={() => handleExpandToggle(UNALLOCATED_KEY, 'all')}
                                                title="Показать затраты по категориям"
                                                aria-expanded={isUnallocatedExpanded}
                                            >
                                                <i className="ti ti-list-details" />
                                            </button>
                                        </td>
                                    </tr>
                                    {isUnallocatedExpanded && (
                                        <tr>
                                            <td colSpan={colCount} className="p-0 bg-light">
                                                <CostsBreakdown
                                                    groups={unallocated.allCostsBreakdown}
                                                    title="Затраты без привязки к товару"
                                                />
                                            </td>
                                        </tr>
                                    )}
                                </>
                            )}
                            <tr className="fw-bold">
                                <td className={`${styles.frozen} ${styles.frozenSku}`}>
                                    <span className="d-md-none">Итого</span>
                                </td>
                                <td className={`${styles.frozen} ${styles.frozenTitle}`}>
                                    <span className="d-none d-md-inline">Итого</span>
                                </td>
                                <td></td>
                                <td className={styles.tags}></td>
                                <td></td>
                                <td></td>
                                <td className="text-end">{formatMoney(totals.revenue)}</td>
                                <td className="text-end">{totals.quantity.toLocaleString('ru-RU')}</td>
                                <td className="text-end">{formatMoney(totals.averageCheckRub)}</td>
                                <td className="text-end text-red">{formatMoney(totals.returnsTotal)}</td>
                                <td className="text-end">{totals.returnsQuantity.toLocaleString('ru-RU')}</td>
                                <td className="text-end"><SppAmount value={totals.revenueWithSpp} missingRows={totals.sppMissingRows} /></td>
                                <td className="text-end"><SppAmount value={totals.vat} missingRows={totals.vatMissingRows} /></td>
                                <td className="text-end">{formatMoney(totals.costPriceTotal)}</td>
                                <td className="text-end">{formatMoney(totals.costPriceSold)}</td>
                                <td className="text-end">{formatMoney(totals.costPriceReturns)}</td>
                                <td className="text-end">{'—'}</td>
                                <td className="text-end">{'—'}</td>
                                <td className="text-end">{'—'}</td>
                                <td className="text-end">{formatMoney(totals.commission)}</td>
                                <td className="text-end">{formatMoney(totals.commissionAverageRub)}</td>
                                <td className="text-end">{formatMoney(totals.adSpend)}</td>
                                <td className="text-end">{formatMoney(totals.cacRub)}</td>
                                <td className="text-end">{formatPercent(totals.drrPercent)}</td>
                                <td className="text-end">{formatMoney(totals.logistics)}</td>
                                <td className="text-end">{formatMoney(totals.otherCosts)}</td>
                                <td className="text-end">{formatMoney(totals.totalCosts)}</td>
                                <td className="text-end">
                                    {totals.profitUnit === null ? '—' : (
                                        <span className={totals.profitUnit >= 0 ? 'text-green' : 'text-red'}>
                                            {formatMoney(totals.profitUnit)}
                                        </span>
                                    )}
                                </td>
                                <td className="text-end">
                                    <span className={totals.profit >= 0 ? 'text-green' : 'text-red'}>
                                        {formatMoney(totals.profit)}
                                    </span>
                                </td>
                                <td className={`text-end ${marginColor(totals.marginPercent)}`}>
                                    {formatPercent(totals.marginPercent)}
                                </td>
                                <td className={`text-end ${roiColor(totals.roiPercent)}`}>
                                    {formatPercent(totals.roiPercent)}
                                </td>
                                {showBuyouts && buyoutCells(totals)}
                                <td></td>
                            </tr>
                        </tfoot>
                    )}
                </table>
            </div>
            {createPortal(
                <div
                    ref={floatingScrollbarRef}
                    className={cn(styles.floatingScrollbar, !showFloatingScrollbar && styles.hidden)}
                    style={floatingScrollbarStyle}
                    aria-hidden="true"
                >
                    <div className={styles.floatingScrollbarInner} />
                </div>,
                document.body
            )}
        </>
    );
};

export default UnitExtendedTable;
