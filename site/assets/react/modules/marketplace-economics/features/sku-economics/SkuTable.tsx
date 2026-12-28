import { useLayoutEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { navClick } from '@/react/shared/lib/navClick';
import { Amount } from '@/react/shared/ui/Amount';
import { SortLink } from '@/react/shared/ui/SortLink';
import { ariaSort, nextSort } from '@/react/shared/ui/sort';
import { useStickyTable } from '@/react/shared/ui/useStickyTable';
import { CostDetails } from './CostDetails';
import { ColumnPicker } from './ColumnPicker';
import { columnsFor, firstDir, headerGroups, visibleColumns } from './columns';
import type { Column, ColumnKind, SortId } from './columns';
import { num, pct, stockQty } from './format';
import type { ReportState } from './state';
import type { SkuMetrics, SkuReport, SkuRow } from './sku-economics.types';

export interface SkuTableProps {
    report: SkuReport;
    /** Вид, с которым загружен отчёт. */
    allocated: boolean;
    /** Управленческий вид: колонки самовыкупов. */
    selfBuyouts: boolean;
    state: ReportState;
    hidden: readonly string[];
    channelLabels: Readonly<Record<string, string>>;
    onChange: (patch: Partial<ReportState>) => void;
    hrefWith: (patch: Partial<ReportState>) => string;
    onToggleColumn: (id: string) => void;
}

const ALIGN: Readonly<Record<ColumnKind, string>> = {
    listing: 'text-start', abc: 'text-center', quantity: 'text-end', money: 'text-end', percent: 'text-end',
};

/** Класс ABC → цвет бейджа и подсказка. */
const ABC = {
    A: ['success', 'Первые 80 %'],
    B: ['warning', 'Следующие 15 %'],
    C: ['secondary', 'Остальные 5 % или оборот ≤ 0'],
    D: ['red', 'СМ3 ≤ 0'],
} as const;

/** Таблица отчёта: двухуровневая шапка с сортировкой, группы или SKU, строки итогов. */
export function SkuTable({ report, allocated, selfBuyouts, state, hidden, channelLabels, onChange, hrefWith, onToggleColumn }: SkuTableProps): JSX.Element {
    const columns = columnsFor(allocated, selfBuyouts);
    const visible = visibleColumns(columns, hidden);
    const groups = report.groups;
    // Колонок перед показателями: у групп одна, у листингов — SKU и наименование.
    const lead = groups !== null ? 1 : 2;
    const cardRef = useStickyTable([hrefWith({}), report.group_by ?? '', visible.map((column) => column.id).join(' ')].join('|'));
    const sortHeader = (id: SortId, label: string): JSX.Element => {
        const next = nextSort(state, id, firstDir(id));

        return <SortLink active={state.sort === id} dir={state.dir} href={hrefWith(next)} onSort={() => onChange(next)}>{label}</SortLink>;
    };
    const drill = (id: string | null): Partial<ReportState> => (report.group_by === 'tag'
        ? { group: '', tags: id === null ? [] : [id], tagsAll: false }
        : { group: '', category: [id ?? 'none'] });
    const totals: [string, SkuMetrics][] = report.unallocated !== null
        ? [['Нераспределено', report.unallocated], ['Итого', report.total]]
        : [['Итого по выбранным', report.total]];

    return (
        <section className="card mb-3 me-table-card" ref={cardRef}>
            <div className="me-table-toolbar">
                <ColumnPicker columns={columns} hidden={hidden} onToggle={onToggleColumn} />
            </div>
            <div className="me-table-scroll" data-economics-scroll tabIndex={0} role="region" aria-label="Экономика SKU">
                <table className="table table-vcenter card-table me-table me-sku-table">
                    <thead>
                        <tr>
                            {groups !== null ? (
                                // Группы по колонкам листинга сервер сортирует по названию.
                                <th className="me-sku-name me-sku-group" scope="col" rowSpan={2} aria-sort={ariaSort(state, 'title')}>
                                    {sortHeader('title', report.group_by === 'tag' ? 'Теги' : 'Категория')}
                                </th>
                            ) : (
                                <>
                                    <th className="me-sku-code" scope="col" rowSpan={2} aria-sort={ariaSort(state, 'sku')}>{sortHeader('sku', 'SKU')}</th>
                                    <th className="me-sku-name" scope="col" rowSpan={2} aria-sort={ariaSort(state, 'title')}>{sortHeader('title', 'Наименование')}</th>
                                </>
                            )}
                            {headerGroups(visible).map((group) => (
                                <th key={group.name} className="me-col-group text-center" scope="colgroup" colSpan={group.span}>{group.name}</th>
                            ))}
                        </tr>
                        <tr>
                            {visible.map((column) => (
                                <th
                                    key={column.id}
                                    className={cn(ALIGN[column.kind], column.kind !== 'money' && 'me-col-pct')}
                                    scope="col"
                                    data-column={column.id}
                                    title={column.hint ?? column.label}
                                    aria-sort={ariaSort(state, column.id)}
                                >
                                    {sortHeader(column.id, column.short)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {(groups ?? []).map((group) => (
                            <tr key={group.id ?? 'none'}>
                                <td className="me-sku-name me-sku-group fw-semibold">
                                    {report.group_by === 'tag' && group.id === null ? (
                                        <strong>{group.name}</strong>
                                    ) : (
                                        <a
                                            href={hrefWith(drill(group.id))}
                                            title={report.group_by === 'tag' ? 'Показать листинги с тегом' : 'Показать листинги категории'}
                                            onClick={navClick(() => onChange(drill(group.id)))}
                                        >
                                            {group.name}
                                        </a>
                                    )}
                                    {' '}
                                    <span className="text-secondary small">· {num(group.listings)}</span>
                                </td>
                                <Cells name={group.name} metrics={group.metrics} columns={visible} />
                            </tr>
                        ))}
                        {report.rows.map((row) => (
                            <tr key={row.listing_id}>
                                <td className="me-sku-code">
                                    <div className="d-flex align-items-center gap-1">
                                        {report.channels.length > 1 && row.channel && (
                                            <span className="badge bg-secondary-lt">{channelLabels[row.channel] ?? row.channel}</span>
                                        )}
                                        <div className="text-secondary small me-sku-code-value"><SkuValue value={row.sku} /></div>
                                    </div>
                                </td>
                                <td className="me-sku-name"><SkuValue value={row.title || row.supplier_sku || ''} /></td>
                                <Cells name={row.sku} metrics={row.metrics} columns={visible} row={row} />
                            </tr>
                        ))}
                        {report.rows.length === 0 && (groups === null || groups.length === 0) && (
                            <tr>
                                <td className="text-secondary py-5" colSpan={visible.length + lead}>
                                    <span className="me-sku-empty d-inline-block">Нет товаров с операциями или остатками по выбранным условиям.</span>
                                </td>
                            </tr>
                        )}
                        {totals.map(([label, metrics]) => (
                            <tr key={label} className="me-totals">
                                <td className="me-sku-summary fw-semibold" colSpan={lead}>{label}</td>
                                <Cells name={label} metrics={metrics} columns={visible} />
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

interface SkuValueProps {
    value: string;
}

/** Длинное значение обрезано; клик раскрывает его целиком, полный текст — и в подсказке. */
function SkuValue({ value }: SkuValueProps): JSX.Element | null {
    const ref = useRef<HTMLSpanElement>(null);
    const [truncated, setTruncated] = useState(false);
    // Раскрытие — только обрезанному значению: иначе каждая ячейка — лишняя остановка Tab.
    // Мерим после каждого рендера (метка канала и набор колонок меняют место под текст); раскрытое не трогаем.
    // ponytail: поворот экрана через границу 575px без нового рендера не перемеряется — ResizeObserver, если понадобится.
    // eslint-disable-next-line react-hooks/exhaustive-deps -- замер нужен после каждого рендера, повтор того же значения рендер не вызывает
    useLayoutEffect(() => {
        const el = ref.current;
        if (el !== null && el.closest('details')?.open !== true) {
            setTruncated(el.scrollWidth > el.clientWidth);
        }
    });
    if (value === '') {
        return null;
    }
    const text = <span ref={ref} className="me-sku-value text-truncate" title={value}>{value}</span>;

    return truncated ? <details><summary>{text}</summary></details> : text;
}

interface CellsProps {
    name: string;
    metrics: SkuMetrics;
    columns: readonly Column[];
    /** Строка SKU; у групп и итогов её нет — колонки листинга пусты. */
    row?: SkuRow;
}

function Cells({ name, metrics, columns, row }: CellsProps): JSX.Element {
    return (
        <>
            {columns.map((column) => (
                <td key={column.id} className={ALIGN[column.kind]} data-column={column.id}>
                    {column.id === 'totalCosts'
                        ? <CostDetails metrics={metrics} name={name} />
                        : cell(column, metrics, row)}
                </td>
            ))}
        </>
    );
}

/** Значения готовые: остров их только форматирует. */
function cell(column: Column, metrics: SkuMetrics, row: SkuRow | undefined): ReactNode {
    if (column.kind === 'listing') {
        if (row === undefined) {
            return null;
        }
        const value = column.id === 'tags' ? row.tags.join(', ') : column.id === 'supplierSku' ? row.supplier_sku : row.category;

        return <SkuValue value={value ?? ''} />;
    }
    if (column.kind === 'abc') {
        const grade = row === undefined ? null : column.id === 'abcProfit' ? row.abc_profit : row.abc_revenue;
        if (grade === null) {
            return '—';
        }
        const [color, title] = ABC[grade];

        return <span className={`badge bg-${color}-lt`} title={grade === 'C' && column.id === 'abcProfit' ? 'Остальные 5 % прибыли' : title}>{grade}</span>;
    }
    if (column.kind === 'quantity') {
        if (column.id === 'stockQty') {
            return stockQty(metrics.stock_qty);
        }

        if (column.id === 'selfBuyoutQty') {
            return num(metrics.self_buyout_qty);
        }

        return num(column.id === 'returnsQty' ? metrics.returns_qty : metrics.sales_qty);
    }
    const value = column.metric === undefined ? null : metrics[column.metric];
    if (column.kind === 'percent') {
        return pct(typeof value === 'number' ? value : null, column.id === 'costPriceSoldPct' ? 2 : 1);
    }

    return typeof value === 'string' ? <Amount value={value} /> : <span className="vf-amount">—</span>;
}
