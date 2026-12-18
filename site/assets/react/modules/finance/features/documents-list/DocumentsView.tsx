import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { navClick } from '@/react/shared/lib/navClick';
import { Amount } from '@/react/shared/ui/Amount';
import { Pagination } from '@/react/shared/ui/Pagination';
import { chipsFor, LIMITS, ROUTES, tabHref, withFilter } from './filters';
import type { ListState } from './filters';
import { FilterBar } from './FilterBar';
import { DocumentsTable, operationCount } from './DocumentsTable';
import type { Choices, DocumentRow, DocumentsPage, Tab, Totals } from './documents.types';

const TAB_LABELS: Record<Tab, string> = { index: 'Документы ОПиУ', operations: 'Операции', deleted: 'Удалённые' };
const tabs: Tab[] = ['index', 'operations', 'deleted'];
const documentCount = (n: number): string => `${formatDecimal(String(n), 0)} ${pluralRu(n, ['документ', 'документа', 'документов'])}`;

interface Notice { text: string; variant: 'success' | 'danger' }
interface ViewProps {
    tab: Tab;
    canWrite: boolean;
    state: ListState;
    choices: Choices;
    data: DocumentsPage | null;
    loading: boolean;
    error: string | null;
    notice: Notice | null;
    onDismissNotice: () => void;
    hrefFor: (state: ListState) => string;
    onChange: (state: ListState) => void;
    onRetry: () => void;
    onCounterpartyPicked: (item: PickerItem) => void;
    onDelete: (row: DocumentRow) => void;
    onRestore: (row: DocumentRow) => void;
}

function TotalsBar({ totals, tab }: { totals: Totals; tab: Tab }): JSX.Element {
    const count = tab === 'operations' ? `${operationCount(totals.operations)} · ${documentCount(totals.documents)}` : `${documentCount(totals.documents)} · ${operationCount(totals.operations)}`;

    return <div className="vf-bar vf-docs__totals" role="status">
        <span>Найдено {count}</span>
        <span className="vf-docs__total">Доходы <strong><Amount value={totals.income} income /></strong></span>
        <span className="vf-docs__total">Расходы <strong><Amount value={totals.expense} /></strong></span>
        <span className="vf-docs__total vf-docs__total--result">Результат <strong><Amount value={totals.result} currency="₽" /></strong></span>
        {totals.others.map((other) => <span className="vf-docs__total vf-docs__other" key={other.currency}>в том числе в валюте {other.currency}: доходы <Amount value={other.income} currency={currencySymbol(other.currency)} />, расходы <Amount value={other.expense} currency={currencySymbol(other.currency)} />, результат <Amount value={other.result} currency={currencySymbol(other.currency)} /></span>)}
        {totals.hasUnconverted && <span className="vf-docs__total vf-docs__other">На дату части валютных оплат нет курса ЦБ — в рублёвый итог они не вошли</span>}
    </div>;
}

interface EmptyProps { tab: Tab; canWrite: boolean; hasFilters: boolean; onReset: () => void; resetHref: string }
function Empty({ tab, canWrite, hasFilters, onReset, resetHref }: EmptyProps): JSX.Element {
    const isDeleted = tab === 'deleted';
    const isOperations = tab === 'operations';
    const title = isDeleted ? 'Удалённых документов ОПиУ нет' : hasFilters ? `${isOperations ? 'Операции' : 'Документы'} не найдены` : `${isOperations ? 'Операций' : 'Документов'} ОПиУ пока нет`;
    const hint = isDeleted ? 'Удалённые из списка документы появятся здесь, их можно будет восстановить.' : hasFilters ? 'По выбранным фильтрам ничего нет. Измените фильтры или сбросьте их.' : isOperations ? 'Операции появляются вместе с документами ОПиУ: добавьте документ вручную или создайте его из операции ДДС.' : 'Добавьте документ вручную или создайте его из операции ДДС.';

    return (
        <div className="vf-empty">
            <span className="empty-icon" aria-hidden="true"><i className={`ti ${isDeleted ? 'ti-trash' : hasFilters ? 'ti-search' : isOperations ? 'ti-list-details' : 'ti-file-invoice'}`} /></span>
            <div className="vf-empty__title">{title}</div><div className="vf-empty__hint">{hint}</div>
            {!isDeleted && <div className="btn-list">
                {hasFilters ? <a href={resetHref} className="btn btn-sm" onClick={navClick(onReset)}>Сбросить фильтры</a> : <>
                    {canWrite && <a href="/documents/new" className="btn btn-primary btn-sm"><i className="ti ti-plus me-1" aria-hidden="true" />Добавить документ</a>}
                    <a href="/finance/cash-transactions/" className="btn btn-sm">Операции ДДС</a>
                </>}
            </div>}
        </div>
    );
}

export function DocumentsView(props: ViewProps): JSX.Element {
    const { tab, state, data, choices, canWrite, hrefFor, onChange } = props;
    const deleted = tab === 'deleted';
    const hasFilters = Object.keys(state.filters).length > 0;
    const reset = { ...state, filters: {}, page: 1 };
    const chips = chipsFor(state.filters, choices).map(({ label, keys }) => {
        const next = withFilter(state, Object.fromEntries(keys.map((key) => [key, ''])));

        return { label, href: hrefFor(next), onRemove: () => onChange(next) };
    });

    return (
        <>
            <div className="vf-page-head">
                <div className="vf-page-head__title">
                    <nav aria-label="Путь"><ol className="breadcrumb"><li className="breadcrumb-item">Доходы и расходы</li>{deleted ? <><li className="breadcrumb-item"><a href="/documents/resume">Документы ОПиУ</a></li><li className="breadcrumb-item active" aria-current="page">Удалённые</li></> : <li className="breadcrumb-item active" aria-current="page">Документы ОПиУ</li>}</ol></nav>
                    <h1>{deleted ? 'Удалённые документы ОПиУ' : 'Документы ОПиУ'}</h1>
                    <p className="vf-page-head__lead">{deleted ? 'Удалённые документы не входят в ОПиУ. Восстановленный документ вернётся в список со всеми операциями.' : 'Документы, из которых строится отчёт о прибылях и убытках. В одном документе может быть несколько операций: по разным статьям и проектам.'}</p>
                </div>
                {!deleted && <div className="btn-list d-print-none">
                    <a href="/documents/operations/export.json" className="btn" title="Скачать все операции документов ОПиУ в формате JSON" download><i className="ti ti-download me-1" aria-hidden="true" />Выгрузить JSON</a>
                    {canWrite && <a href="/documents/new" className="btn btn-primary"><i className="ti ti-plus me-1" aria-hidden="true" />Добавить документ</a>}
                </div>}
            </div>
            {props.notice && <div className={`alert alert-${props.notice.variant} alert-dismissible mb-3`} role={props.notice.variant === 'danger' ? 'alert' : 'status'}>{props.notice.text}<button type="button" className="btn-close" aria-label="Закрыть" onClick={props.onDismissNotice} /></div>}
            <div className="card vf-card vf-docs mb-4" aria-busy={props.loading}>
                <div className="card-header"><ul className="nav nav-tabs card-header-tabs">
                    {tabs.map((target) => <li className="nav-item" key={target}><a className={`nav-link${tab === target ? ' active' : ''}`} aria-current={tab === target ? 'page' : undefined} href={tab === target ? hrefFor(state) : tabHref(tab, target, state)} onClick={tab === target ? navClick(() => undefined) : undefined}>{TAB_LABELS[target]}{target === tab && !deleted && data !== null && <span className="cnt">{formatDecimal(String(data.total), 0)}</span>}</a></li>)}
                </ul></div>
                {!deleted && <><FilterBar state={state} choices={choices} onChange={onChange} hrefFor={hrefFor} onCounterpartyPicked={props.onCounterpartyPicked} /><AppliedFilters items={chips} resetHref={hrefFor(reset)} onResetAll={() => onChange(reset)} /></>}
                {deleted && state.filters.category && <div className="alert alert-info m-3 mb-0" data-deleted-category-filter>Показаны только документы с операциями по выбранной статье ОПиУ. <a href={ROUTES.deleted} onClick={navClick(() => onChange({ ...reset, limit: 20 }))}>Показать все удалённые</a></div>}
                {props.loading ? <div className="vf-empty" role="status"><div className="spinner-border" aria-hidden="true" /><div className="vf-empty__title">Загрузка…</div></div> : props.error !== null ? <div className="alert alert-danger m-3" role="alert"><div>{props.error}</div><button type="button" className="btn btn-sm mt-2" onClick={props.onRetry}>Повторить</button></div> : data !== null && <>
                    {data.totals && (data.items.length > 0 || hasFilters) && <TotalsBar totals={data.totals} tab={tab} />}
                    {data.items.length === 0 ? <Empty tab={tab} canWrite={canWrite} hasFilters={hasFilters} resetHref={hrefFor(reset)} onReset={() => onChange(reset)} /> : <DocumentsTable rows={data.items} tab={tab} canWrite={canWrite} onDelete={props.onDelete} onRestore={props.onRestore} />}
                </>}
                <div className="card-footer d-flex flex-column flex-md-row align-items-center gap-2">
                    <div className="d-flex align-items-center gap-2"><label htmlFor="document-limit" className="form-label mb-0">Показывать по</label><select className="form-select form-select-sm" id="document-limit" name="limit" value={state.limit} onChange={(event) => onChange({ ...state, page: 1, limit: Number(event.target.value) })}>{LIMITS.map((limit) => <option key={limit} value={limit}>{limit}</option>)}</select></div>
                    {data !== null && <div className="ms-md-auto w-100 w-md-auto"><Pagination page={data.page} perPage={data.limit} total={data.total} hrefFor={(page) => hrefFor({ ...state, page })} onPage={(page) => onChange({ ...state, page })} /></div>}
                </div>
            </div>
        </>
    );
}
