import { useMemo, useState } from 'react';
import { ApiError } from '@/api/client';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { Amount } from '@/react/shared/ui/Amount';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { Pagination } from '@/react/shared/ui/Pagination';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import { pageOf, pageParam, paramCodec } from '../auto-rules/common/params';
import type { PageProps } from '../operation/types';
import { ROUTES } from '../transactions-list/transactions.api';
import { statementParty } from './import';
import { API_URLS, IMPORT_ROUTES, importApi } from './import.api';
import type { Statement, StatementResult, StatementRow } from './import.api';
import { ImportShell, ProblemCard } from './ImportShell';
import { Totals } from './Totals';
import { useImportStep } from './useImportStep';

const codec = paramCodec(['page']);
const NO_ANSWER = 'Сервер не ответил, импорт мог выполниться. Проверьте журнал импортов. Повтор той же выписки не создаёт вторые операции.';

/** Предпросмотр выписки 1С и, после записи, итог на том же месте. */
export function Bank1CPreviewPage({ csrfToken, canWrite }: PageProps): JSX.Element {
    const api = useMemo(() => importApi(csrfToken), [csrfToken]);
    const { state, navigate, hrefFor } = useUrlState(codec.read, codec.toSearch);
    const { resource, problem, refuse } = useImportStep<Statement>(API_URLS.statement(pageOf(state.page)), IMPORT_ROUTES.bank1c);
    // Согласие — для выписки, при которой его дали: во второй вкладке могли загрузить другую.
    const [overwriteFor, setOverwriteFor] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [result, setResult] = useState<StatementResult | null>(null);
    const { data } = resource;

    const commit = (previewId: string): void => {
        setBusy(true);
        setNotice(null);
        api.commitStatement(previewId, overwriteFor === previewId).then(
            (done) => {
                setResult(done);
                // Предпросмотра больше нет: обновление страницы откроет загрузку, а не ошибку.
                window.history.replaceState(null, '', IMPORT_ROUTES.bank1c);
                window.scrollTo({ top: 0 });
            },
            (error: unknown) => {
                if (!refuse(error)) {
                    setNotice({ variant: 'danger', text: error instanceof ApiError && [0, 502, 504].includes(error.status) ? NO_ANSWER : errorText(error) });
                }
            },
        ).finally(() => setBusy(false));
    };

    if (result !== null) {
        return <StatementDone result={result} />;
    }

    return (
        <ImportShell
            title="Предпросмотр выписки 1С"
            lead={data === null ? undefined : `${data.file_name ?? 'Выписка'} · ${data.account_name}${data.account_number === null ? '' : ` (№ ${data.account_number})`} · операций: ${data.total}`}
            actions={problem === null && data !== null ? <a href={IMPORT_ROUTES.bank1cCsv} className="btn" download>Скачать CSV</a> : undefined}
            notice={notice}
            onNoticeClose={() => setNotice(null)}
        >
            {problem !== null ? <ProblemCard problem={problem} onReload={() => window.location.reload()} /> : (
                <LoadState resource={resource} skeleton={<BlockSkeleton label="Загружаю выписку" lines={8} />} resetHref={IMPORT_ROUTES.bank1cPreview} resetLabel="К первой странице">
                    {(page) => (
                        <>
                            <div className="card mb-3">
                                <div className="table-responsive position-relative">
                                    <table className="table card-table">
                                        <thead><tr><th>Дата</th><th>Документ</th><th>Контрагент</th><th>Назначение</th><th className="text-end">Сумма</th><th>Статус контрагента</th></tr></thead>
                                        <tbody>
                                            {page.items.length === 0 && <tr><td colSpan={6} className="text-center text-secondary">В выписке нет операций</td></tr>}
                                            {page.items.map((row, i) => <Row key={`${page.page}-${i}`} row={row} />)}
                                        </tbody>
                                    </table>
                                </div>
                                {page.total > page.limit && (
                                    <div className="card-footer">
                                        <Pagination page={page.page} perPage={page.limit} total={page.total} hrefFor={(next) => hrefFor({ page: pageParam(next) })} onPage={(next) => { navigate({ page: pageParam(next) }); window.scrollTo({ top: 0 }); }} />
                                    </div>
                                )}
                            </div>
                            <div className="card">
                                <div className="card-body">
                                    <label className="form-check mb-0">
                                        <input type="checkbox" className="form-check-input" checked={overwriteFor === page.preview_id} disabled={!canWrite || busy} onChange={(e) => setOverwriteFor(e.target.checked ? page.preview_id : null)} />
                                        <span className="form-check-label">Перезаписывать дубли</span>
                                        <span className="form-check-description">Операции, которые уже есть, получат данные из этой выписки. Без отметки они не изменятся.</span>
                                    </label>
                                </div>
                                <div className="card-footer d-flex justify-content-between gap-2">
                                    <a href={IMPORT_ROUTES.bank1c} className="btn">Другой файл</a>
                                    {canWrite && <button type="button" className="btn btn-primary" disabled={busy || page.total === 0} onClick={() => commit(page.preview_id)}>{busy ? 'Импортирую…' : 'Импортировать'}</button>}
                                </div>
                            </div>
                        </>
                    )}
                </LoadState>
            )}
        </ImportShell>
    );
}

const STATUSES: Readonly<Record<string, readonly [string, string]>> = {
    FOUND: ['bg-green-lt', 'Найден'],
    WILL_CREATE: ['bg-yellow-lt', 'Будет создан'],
    CARD_PAYMENT: ['bg-blue-lt', 'Оплата картой — без контрагента'],
};

function Row({ row }: { row: StatementRow }): JSX.Element {
    const party = statementParty(row);
    const [color, status] = STATUSES[row.counterparty_status ?? ''] ?? ['bg-secondary-lt', 'Неизвестно'];
    const inflow = row.direction === 'inflow';

    return (
        <tr>
            <td className="text-nowrap">{row.date ?? '—'}</td>
            <td>
                {row.doc_type !== null && <div className="text-secondary">{row.doc_type}</div>}
                {row.doc_number !== null && <div className="fw-semibold">№ {row.doc_number}</div>}
                {row.doc_type === null && row.doc_number === null && '—'}
            </td>
            <td>
                <div>{party.name}</div>
                {party.account !== null && <div className="text-secondary small">{party.account}</div>}
            </td>
            <td className="text-break">{row.purpose ?? '—'}</td>
            <td className="text-end text-nowrap">{row.amount === null ? '—' : <Amount value={row.amount} income={inflow} signed={inflow} negate={row.direction === 'outflow'} />}</td>
            <td><span className={`badge ${color}`}>{status}</span></td>
        </tr>
    );
}

function StatementDone({ result }: { result: StatementResult }): JSX.Element {
    const period = result.min_date === null || result.max_date === null ? '—' : result.min_date === result.max_date ? formatDateRu(result.min_date) : `${formatDateRu(result.min_date)} – ${formatDateRu(result.max_date)}`;

    return (
        <ImportShell title="Выписка 1С импортирована" lead={`${result.file_name ?? 'Выписка'} · ${result.account_name}`}>
            <div className="card" role="status">
                <Totals rows={[['Создано операций', result.created], ['Найдено дублей', result.duplicates], ['Ошибок', result.errors], ['Даты созданных операций', period]]} />
                <div className="card-footer btn-list">
                    {result.created > 0 && <a href={IMPORT_ROUTES.assign(result.import_log_id)} className="btn btn-primary">Разнести операции</a>}
                    <a href={ROUTES.index} className="btn">К операциям</a>
                    <a href={IMPORT_ROUTES.logs} className="btn">Журнал импортов</a>
                    <a href={IMPORT_ROUTES.bank1c} className="btn">Импортировать ещё файл</a>
                </div>
            </div>
        </ImportShell>
    );
}
