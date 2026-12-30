import { useId, useMemo, useState } from 'react';
import { currencySymbol } from '@/react/shared/format/amount';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { Pagination } from '@/react/shared/ui/Pagination';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import { pageParam, paramCodec } from '../auto-rules/common/params';
import type { Params } from '../auto-rules/common/params';
import type { PageProps } from '../operation/types';
import { ACTION_LABELS, reasonLabel, ROW_LABELS, rowNumber, SOURCES } from './import';
import type { PlanAction } from './import';
import { API_URLS, IMPORT_ROUTES, importApi } from './import.api';
import type { Plan, PlanRow } from './import.api';
import { ImportShell, ProblemCard } from './ImportShell';
import { useImportStep } from './useImportStep';
import { useSelection } from './useSelection';

const codec = paramCodec(['filter', 'page']);

/** Шаг «Предпросмотр»: что создать, что обновить, что пропустить. */
export function PreviewPage(props: PageProps): JSX.Element {
    const { state, navigate, hrefFor } = useUrlState(codec.read, codec.toSearch);
    const { resource, problem, refuse } = useImportStep<Plan>(API_URLS.plan(codec.toSearch(state)), IMPORT_ROUTES.file);
    const [notice, setNotice] = useState<Notice | null>(null);
    const failed = (error: unknown): void => {
        if (!refuse(error)) {
            setNotice({ variant: 'danger', text: errorText(error) });
        }
    };

    return (
        <ImportShell title="Предпросмотр импорта" lead={resource.data?.file_name} notice={notice} onNoticeClose={() => setNotice(null)}>
            {problem !== null ? <ProblemCard problem={problem} onReload={() => window.location.reload()} /> : (
                <LoadState resource={resource} skeleton={<BlockSkeleton label="Сверяю файл с операциями" lines={8} />} resetHref={IMPORT_ROUTES.preview}>
                    {(plan) => <PlanView {...props} plan={plan} params={state} hrefFor={hrefFor} onParams={navigate} onFailed={failed} reload={resource.reload} />}
                </LoadState>
            )}
        </ImportShell>
    );
}

type PlanParams = Params<'filter' | 'page'>;

interface PlanViewProps extends PageProps {
    plan: Plan;
    params: PlanParams;
    hrefFor: (params: PlanParams) => string;
    onParams: (params: PlanParams) => void;
    onFailed: (error: unknown) => void;
    reload: () => void;
}

function PlanView({ plan, params, csrfToken, canWrite, hrefFor, onParams, onFailed, reload }: PlanViewProps): JSX.Element {
    const api = useMemo(() => importApi(csrfToken), [csrfToken]);
    const selection = useSelection(plan, api, onFailed, reload);
    const [starting, setStarting] = useState(false);
    const id = useId();
    const { summary } = plan;
    const locked = !canWrite || starting || selection.locked;
    useReloadOnReturn(starting);

    const go = (next: PlanParams, top = false): void => {
        void selection.settled().then(() => {
            onParams(next);
            if (top) {
                window.scrollTo({ top: 0 });
            }
        });
    };
    const start = (): void => {
        setStarting(true);
        selection.settled().then(() => api.commitFile(selection.marks())).then(
            ({ job_id: jobId, delivered }) => {
                if (!delivered) {
                    leaveNotice('Задание сохранено, но очередь временно недоступна: импорт начнётся позже. Загружать файл повторно не нужно.');
                }
                window.location.assign(IMPORT_ROUTES.result(jobId));
            },
            (error: unknown) => {
                setStarting(false);
                onFailed(error);
                window.scrollTo({ top: 0 });
            },
        );
    };
    const pageLink = (page: number): PlanParams => ({ filter: params.filter, page: pageParam(page) });

    return (
        <>
            <div className="alert alert-info">У существующих операций обновляется только описание. Отметьте обновления, которые нужно применить. Конфликты и неотмеченные обновления будут пропущены.</div>
            <div className="card mb-3">
                <div className="card-body d-flex flex-wrap align-items-end gap-2">
                    <div className="flex-fill">
                        <label htmlFor={id} className="form-label">Показать строки</label>
                        <select id={id} className="form-select" value={params.filter ?? ''} disabled={starting} onChange={(e) => go({ filter: e.target.value })}>
                            <option value="">Все строки</option>
                            {(Object.keys(ACTION_LABELS) as PlanAction[]).map((action) => <option key={action} value={action}>{ACTION_LABELS[action]}: {summary[action]}</option>)}
                        </select>
                    </div>
                    {canWrite && summary.update_description > 0 && (
                        <>
                            <button type="button" className="btn" disabled={locked || selection.busy} onClick={() => selection.all('all')}>Выбрать все обновления ({summary.update_description})</button>
                            <button type="button" className="btn" disabled={locked || selection.busy || selection.count === 0} onClick={() => selection.all('none')}>Снять выбор</button>
                        </>
                    )}
                </div>
                <div className="table-responsive position-relative">
                    <table className="table table-vcenter card-table">
                        <thead><tr><th><span className="visually-hidden">Выбор</span></th><th>Строка и действие</th><th>Реквизиты</th><th>Текущее описание</th><th>Описание из файла</th></tr></thead>
                        <tbody>
                            {plan.items.length === 0 && <tr><td colSpan={5} className="text-center text-secondary">Таких строк нет</td></tr>}
                            {plan.items.map((row) => <Row key={row.row_id} row={row} selected={selection.isSelected(row.row_id)} disabled={locked} onSelect={(selected) => selection.toggle(row.row_id, selected)} />)}
                        </tbody>
                    </table>
                </div>
                {plan.total > plan.limit && (
                    <div className="card-footer">
                        <Pagination page={plan.page} perPage={plan.limit} total={plan.total} hrefFor={(page) => hrefFor(pageLink(page))} onPage={(page) => go(pageLink(page), true)} />
                    </div>
                )}
            </div>
            <div className="card">
                <div className="card-body" data-testid="import-summary">
                    Создать операций: <strong>{summary.create}</strong>. Обновить описаний: <strong aria-live="polite">{selection.count}</strong>. Конфликтов: {summary.conflict}. Ошибок: {summary.invalid}.
                </div>
                <div className="card-footer d-flex justify-content-between gap-2">
                    <a href={IMPORT_ROUTES.mapping} className="btn">К колонкам</a>
                    {canWrite && <button type="button" className="btn btn-primary" disabled={locked} onClick={start}>{starting ? 'Запускаю…' : 'Запустить импорт'}</button>}
                </div>
            </div>
        </>
    );
}

interface RowProps {
    row: PlanRow;
    selected: boolean;
    disabled: boolean;
    onSelect: (selected: boolean) => void;
}

function Row({ row, selected, disabled, onSelect }: RowProps): JSX.Element {
    const { operation } = row;
    const number = rowNumber(row.row_id);
    const reason = reasonLabel(row.reason);
    /** Реквизит операции, а если в файле он другой — и значение файла. */
    const detail = (ofOperation: string | null | undefined, ofFile: string | null, label = ''): JSX.Element => (
        <div>
            {label}{(operation === null ? ofFile : ofOperation) || '—'}
            {operation !== null && (ofFile ?? '') !== (ofOperation ?? '') && <div className="text-secondary small">В файле: {ofFile || '—'}</div>}
        </div>
    );

    return (
        <tr>
            <td>{row.action === 'update_description' && <input type="checkbox" className="form-check-input" aria-label={`Обновить описание, строка ${number}`} checked={selected} disabled={disabled} onChange={(e) => onSelect(e.target.checked)} />}</td>
            <td>
                <div className="text-secondary small">Строка {number}</div>
                <div>{ROW_LABELS[row.action]}</div>
                {reason !== null && <div className="text-secondary small">{reason}</div>}
            </td>
            <td>
                <div>{row.date === null ? '—' : formatDateRu(row.date)}</div>
                <div className="text-nowrap">{row.amount === null ? '—' : <Amount value={row.amount} income={row.direction === 'INFLOW'} signed={row.direction === 'INFLOW'} negate={row.direction === 'OUTFLOW'} currency={currencySymbol(row.currency)} />}</div>
                {detail(operation?.doc_number, row.doc_number, 'Документ: ')}
                {detail(operation?.counterparty, row.counterparty, 'Контрагент: ')}
                {operation !== null && <div className="text-secondary small">Источник: {operation.import_source === null ? '—' : SOURCES[operation.import_source] ?? operation.import_source}</div>}
                {row.errors.map((error) => <div key={error} className="text-danger small">{error}</div>)}
            </td>
            <td className="text-break vf-multiline">{operation?.description || '—'}</td>
            <td className="text-break vf-multiline">{row.description || '—'}</td>
        </tr>
    );
}
