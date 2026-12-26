import { useEffect, useRef } from 'react';
import { stickyTable } from '@/sticky_table.js';
import { Amount } from '@/react/shared/ui/Amount';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { pluralRu } from '@/react/shared/format/plural';
import type { DocumentRow, ForeignAmount, OperationRow, Tab } from './documents.types';

const operations = ['операция', 'операции', 'операций'] as const;
export const operationCount = (n: number): string => `${formatDecimal(String(n), 0)} ${pluralRu(n, operations)}`;

function Money({ value, currency = 'RUB', income = false }: { value: string | null; currency?: string; income?: boolean }): JSX.Element {
    return value !== null && !/^-?0(?:\.0+)?$/.test(value) ? <Amount value={value} income={income} currency={currency === 'RUB' ? null : currencySymbol(currency)} /> : <>—</>;
}

function Foreign({ foreign }: { foreign: ForeignAmount | null }): JSX.Element | null {
    if (!foreign) return null;

    return <div className="vf-sub" data-fx><Amount value={foreign.amount} currency={currencySymbol(foreign.currency)} />{foreign.rate === null ? ' · нет курса ЦБ, в итог не входит' : ` × ${formatDecimal(foreign.rate, 4)}`}</div>;
}

function DocumentTitle({ row, tab }: { row: DocumentRow; tab: Tab }): JSX.Element {
    const href = `/documents/${encodeURIComponent(row.documentId)}`;

    return (
        <>
            <div className="vf-doc__title">
                {tab === 'deleted' ? <span className="vf-strong">{row.typeLabel}</span> : <a className="vf-strong" href={href}>{row.typeLabel}</a>}
                {row.number && <span className="vf-doc__number">№ {row.number}</span>}
                {tab !== 'deleted' && <>
                    {row.payrollManaged && <span className="badge vf-doc-badge">Из ведомости</span>}
                    {row.dealManaged && <span className="badge vf-doc-badge">Из сделки</span>}
                    {row.cashTransactionId && <span className="badge vf-doc-badge">Из ДДС</span>}
                    {row.refund && <span className="badge vf-doc-badge" data-refund title="Возврат вычитается из своей статьи">Возврат</span>}
                    {['DRAFT', 'INACTIVE'].includes(row.status) && <span className="badge vf-doc-badge">{row.statusLabel}</span>}
                    {row.violation && <span className="vf-ops-badge-warn" title="Документ создан без полного маппинга категорий ОПиУ">Без маппинга</span>}
                </>}
            </div>
            {row.description && <div className="vf-sub vf-doc__desc" title={row.description}>{row.description}</div>}
        </>
    );
}

interface Meta { category: string | null; project: string | null; responsibilityCenter: string | null; counterparty: string | null }
function CombinedMeta({ meta }: { meta: Meta }): JSX.Element {
    return <div className="vf-sub vf-doc__meta">{[meta.category, meta.project, meta.responsibilityCenter, meta.counterparty].filter(Boolean).join(' · ') || '—'}</div>;
}

function MetaCells({ meta, uncategorized = 0, warn = false }: { meta: Meta; uncategorized?: number; warn?: boolean }): JSX.Element {
    return (
        <>
            <td className="vf-docs-col-meta">{warn ? <span className="vf-ops-badge-warn">Нужно указать статью</span> : (meta.category ?? '—')}{uncategorized > 0 && !warn && <div className="vf-sub">{uncategorized} без статьи</div>}</td>
            <td className="vf-docs-col-meta">{meta.project ?? '—'}{meta.responsibilityCenter && <div className="vf-sub">{meta.responsibilityCenter}</div>}</td>
            <td className="vf-docs-col-meta">{meta.counterparty ?? '—'}</td>
        </>
    );
}

function names(values: (string | null)[], labels: readonly [string, string, string]): string | null {
    const distinct = Array.from(new Set(values.filter(Boolean)));
    if (distinct.length > 1) return `${distinct.length} ${pluralRu(distinct.length, labels)}`;

    return distinct[0] ?? null;
}

function documentMeta(row: DocumentRow): Meta {
    if (row.operations.length === 0) return row;

    return {
        category: names(row.operations.map((op) => op.category), ['статья', 'статьи', 'статей']),
        project: names(row.operations.map((op) => op.project), ['проект', 'проекта', 'проектов']),
        responsibilityCenter: names(row.operations.map((op) => op.responsibilityCenter), ['ЦФО', 'ЦФО', 'ЦФО']),
        counterparty: names(row.operations.map((op) => op.counterparty), ['контрагент', 'контрагента', 'контрагентов']),
    };
}

interface RowActionsProps { row: DocumentRow; tab: Tab; canWrite: boolean; onDelete: (row: DocumentRow) => void }
function RowActions({ row, tab, canWrite, onDelete }: RowActionsProps): JSX.Element {
    const base = `/documents/${encodeURIComponent(row.documentId)}`;
    const operation = tab === 'operations';
    const label = row.number ? `${row.typeLabel} № ${row.number}` : row.description || row.typeLabel;

    return (
        <td className="vf-actions text-end">
            <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn btn-ghost-secondary btn-icon btn-sm" ariaLabel={`Действия с документом ${label}`}>
                {(close) => <>
                    {operation && canWrite && !row.payrollManaged && !row.dealManaged && <a className="dropdown-item" role="menuitem" href={`${base}/edit`}><i className="ti ti-pencil me-2" aria-hidden="true" />Открыть документ</a>}
                    <a className="dropdown-item" role="menuitem" href={base}><i className="ti ti-eye me-2" aria-hidden="true" />{operation ? 'Просмотр документа' : 'Просмотр'}</a>
                    {!operation && canWrite && !row.payrollManaged && !row.dealManaged && <a className="dropdown-item" role="menuitem" href={`${base}/edit`}><i className="ti ti-pencil me-2" aria-hidden="true" />Редактировать</a>}
                    {!operation && canWrite && !row.payrollManaged && !row.dealManaged && !row.refund && <a className="dropdown-item" role="menuitem" href={`${base}/copy`}><i className="ti ti-copy me-2" aria-hidden="true" />Копировать</a>}
                    {row.cashTransactionId && <a className="dropdown-item" role="menuitem" href={`/finance/cash-transactions/${encodeURIComponent(row.cashTransactionId)}`}><i className="ti ti-arrows-exchange me-2" aria-hidden="true" />Открыть операцию ДДС</a>}
                    {!operation && canWrite && !row.payrollManaged && !row.dealManaged && <><div className="dropdown-divider" /><button className="dropdown-item text-danger" role="menuitem" data-document-delete-trigger type="button" onClick={() => { close(); onDelete(row); }}><i className="ti ti-trash me-2" aria-hidden="true" />Удалить</button></>}
                </>}
            </DropdownMenu>
        </td>
    );
}

function ExpandedOperation({ op, index, count }: { op: OperationRow; index: number; count: number }): JSX.Element {
    return (
        <tr className="vf-doc__op" data-document-operation={op.id}>
            <td />
            <td>
                <div className="vf-sub">Операция {index + 1} из {count}</div>
                {op.comment && <div className="vf-sub vf-doc__desc" title={op.comment}>{op.comment}</div>}
                <CombinedMeta meta={{ ...op, category: op.category ?? 'Нужно указать статью' }} />
            </td>
            <MetaCells meta={op} warn={!op.category} />
            <td className="text-end text-nowrap">{op.nature === 'INCOME' && op.contribution !== null && <Amount value={op.contribution} income currency={op.currency === 'RUB' ? null : currencySymbol(op.currency)} />}</td>
            <td className="text-end text-nowrap">{op.nature === 'EXPENSE' && op.contribution !== null && <Amount value={op.contribution} currency={op.currency === 'RUB' ? null : currencySymbol(op.currency)} />}</td>
            <td className="text-end text-nowrap">{op.contribution === null && <span className="vf-sub" title="Без статьи операция в итог не входит"><Amount value={op.amount} currency={op.currency === 'RUB' ? null : currencySymbol(op.currency)} /></span>}</td>
            <td />
        </tr>
    );
}

function DocumentGroup({ row, canWrite, onDelete }: Omit<RowActionsProps, 'tab'>): JSX.Element {
    const meta = documentMeta(row);
    const uncategorized = row.operations.filter((op) => !op.category).length;
    const warn = uncategorized > 0 && !meta.category;

    return (
        <tbody className="vf-doc" data-document-row={row.id}>
            <tr>
                <td className="vf-docs-table__date text-nowrap">{formatDateRu(row.date)}</td>
                <td className="vf-doc__main">
                    <DocumentTitle row={row} tab="index" />
                    <CombinedMeta meta={{ ...meta, category: warn ? 'Нужно указать статью' : meta.category }} />
                    {row.operationCount > 1 && <details className="vf-doc__toggle"><summary>{operationCount(row.operationCount)}</summary></details>}
                </td>
                <MetaCells meta={meta} uncategorized={uncategorized} warn={warn} />
                <td className="text-end text-nowrap"><Money value={row.income} currency={row.currency} income /></td>
                <td className="text-end text-nowrap"><Money value={row.expense} currency={row.currency} /></td>
                <td className="text-end text-nowrap vf-doc__total"><Money value={row.result} currency={row.currency} />{row.operations.some((op) => op.contribution !== null) && <Foreign foreign={row.foreign} />}</td>
                <RowActions row={row} tab="index" canWrite={canWrite} onDelete={onDelete} />
            </tr>
            {row.operationCount > 1 && row.operations.map((op, index) => <ExpandedOperation key={op.id} op={op} index={index} count={row.operationCount} />)}
        </tbody>
    );
}

function OperationItem({ row, canWrite, onDelete }: Omit<RowActionsProps, 'tab'>): JSX.Element {
    return (
        <tr data-operation-row={row.id}>
            <td className="vf-docs-table__date text-nowrap">{formatDateRu(row.date)}</td>
            <td className="vf-doc__main">
                <DocumentTitle row={row} tab="operations" />
                {row.operationCount > 1 && <div className="vf-sub vf-pnlops__count">В документе {operationCount(row.operationCount)}</div>}
                {row.comment && <div className="vf-sub vf-doc__desc vf-pnlops__comment" title={row.comment}>{row.comment}</div>}
                <CombinedMeta meta={{ ...row, category: row.category ?? 'Нужно указать статью' }} />
            </td>
            <MetaCells meta={row} warn={!row.category} />
            {row.income === null && row.expense === null ? <td className="text-end text-nowrap" colSpan={2}>{row.rawAmount !== null && <span className="vf-sub" title="Без статьи операция в итог не входит"><Amount value={row.rawAmount} currency={row.currency === 'RUB' ? null : currencySymbol(row.currency)} /> · не в итоге</span>}</td> : <>
                <td className="text-end text-nowrap">{row.income === null ? '—' : <><Amount value={row.income} income currency={row.currency === 'RUB' ? null : currencySymbol(row.currency)} /><Foreign foreign={row.foreign} /></>}</td>
                <td className="text-end text-nowrap">{row.expense === null ? '—' : <><Amount value={row.expense} currency={row.currency === 'RUB' ? null : currencySymbol(row.currency)} /><Foreign foreign={row.foreign} /></>}</td>
            </>}
            <RowActions row={row} tab="operations" canWrite={canWrite} onDelete={onDelete} />
        </tr>
    );
}

interface TableProps { rows: DocumentRow[]; tab: Tab; canWrite: boolean; onDelete: (row: DocumentRow) => void; onRestore: (row: DocumentRow) => void }
function DeletedTable({ rows, canWrite, onRestore }: Pick<TableProps, 'rows' | 'canWrite' | 'onRestore'>): JSX.Element {
    return (
        <div className="table-responsive" data-economics-scroll aria-label="Удалённые документы ОПиУ">
            <table className="table card-table vf-table">
                <thead><tr><th className="text-nowrap">Удалён</th><th className="text-nowrap">Дата</th><th>Документ</th><th>Проект</th><th>Контрагент</th><th className="text-end text-nowrap">Доход, ₽</th><th className="text-end text-nowrap">Расход, ₽</th><th className="text-end text-nowrap">Итог, ₽</th><th className="vf-actions"><span className="visually-hidden">Действия</span></th></tr></thead>
                <tbody>{rows.map((row) => {
                    const noRate = row.currency !== 'RUB';
                    const deletedAt = row.deletedAt ?? '';

                    return <tr data-document-row={row.id} key={row.id}>
                        <td className="text-nowrap vf-sub">{formatDateRu(deletedAt.slice(0, 10))} {deletedAt.slice(11, 16)}</td>
                        <td className="text-nowrap">{formatDateRu(row.date)}</td>
                        <td><DocumentTitle row={row} tab="deleted" /></td>
                        <td>{row.project ?? '—'}</td><td>{row.counterparty ?? '—'}</td>
                        <td className="text-end text-nowrap"><Money value={noRate ? null : row.income} income /></td>
                        <td className="text-end text-nowrap"><Money value={noRate ? null : row.expense} /></td>
                        <td className="text-end text-nowrap vf-doc__total">{noRate ? 'нет курса ЦБ' : <Money value={row.result} />}</td>
                        <td className="vf-actions text-end">{canWrite && !row.payrollManaged && !row.dealManaged && <button className="btn btn-sm" type="button" onClick={() => onRestore(row)}>Восстановить</button>}</td>
                    </tr>;
                })}</tbody>
            </table>
        </div>
    );
}

export function DocumentsTable({ rows, tab, canWrite, onDelete, onRestore }: TableProps): JSX.Element {
    const wrapper = useRef<HTMLDivElement>(null);
    useEffect(() => wrapper.current === null ? undefined : stickyTable(wrapper.current, { disclose: false }), [tab]);
    if (tab === 'deleted') return <div ref={wrapper}><DeletedTable rows={rows} canWrite={canWrite} onRestore={onRestore} /></div>;
    const isOperations = tab === 'operations';

    return (
        <div ref={wrapper}>
            <div className="table-responsive" data-economics-scroll aria-label="Документы ОПиУ">
                <table className={`table card-table vf-table vf-docs-table${isOperations ? ' vf-pnlops-table' : ''}`}>
                <thead><tr>
                    <th className="vf-docs-table__date">Дата</th><th>Документ</th><th className="vf-docs-col-meta">Статья ОПиУ</th><th className="vf-docs-col-meta">Проект / ЦФО</th><th className="vf-docs-col-meta">Контрагент</th><th className="text-end text-nowrap">Доход, ₽</th><th className="text-end text-nowrap">Расход, ₽</th>{!isOperations && <th className="text-end text-nowrap">Итог, ₽</th>}<th className="vf-actions"><span className="visually-hidden">Действия</span></th>
                </tr></thead>
                {isOperations ? <tbody>{rows.map((row) => <OperationItem key={row.id} row={row} canWrite={canWrite} onDelete={onDelete} />)}</tbody> : rows.map((row) => <DocumentGroup key={row.id} row={row} canWrite={canWrite} onDelete={onDelete} />)}
                </table>
            </div>
        </div>
    );
}
