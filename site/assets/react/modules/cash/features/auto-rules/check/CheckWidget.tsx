import { useState } from 'react';
import type { FormEvent } from 'react';
import { useDelayedBusy } from '@/react/shared/lib/useDelayedBusy';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { API_URLS } from '../common/autoRules.api';
import type { CheckResult } from '../common/autoRules.api';
import { BlockSkeleton, LoadState } from '../common/LoadState';
import { paramCodec } from '../common/params';
import type { Params } from '../common/params';
import { ROUTES } from '../common/routes';
import { useResource } from '../common/useResource';
import type { CheckPageProps } from '../types';
import { CHECK_COLUMNS, CheckView } from './CheckView';

const checkParams = paramCodec(['dateFrom', 'dateTo', 'limit'] as const);
type CheckParams = Params<'dateFrom' | 'dateTo' | 'limit'>;

/** «Проверка правила»: период и лимит в адресе; расчёт тяжёлый (до 6 мес./200 строк) — видно, что идёт. */
export function CheckWidget({ ruleId }: CheckPageProps): JSX.Element {
    const url = useUrlState(checkParams.read, checkParams.toSearch);
    const resource = useResource<CheckResult>(API_URLS.check(ruleId, checkParams.toSearch(url.state)));
    const checking = useDelayedBusy(resource.loading);
    const data = resource.data;
    // Поля формы — применённые сервером значения (он приводит лимит к 10–200), до ответа — из адреса.
    const initial: CheckParams = data
        ? { dateFrom: data.filter.date_from, dateTo: data.filter.date_to, limit: String(data.filter.limit) }
        : { dateFrom: url.state.dateFrom ?? '', dateTo: url.state.dateTo ?? '', limit: url.state.limit ?? '' };
    const submit = (next: CheckParams): void => {
        if (checkParams.toSearch(next) === checkParams.toSearch(url.state)) {
            resource.reload();
        } else {
            url.navigate(next);
        }
    };

    return (
        <div className="container-xl mt-3">
            {data?.alerts.map((alert) => <div key={alert.message} className={`alert alert-${alert.level}`}>{alert.message}</div>)}
            {data && (
                <div className="d-flex align-items-center mb-2">
                    <h2 className="page-title">Совпадения по правилу: {data.rule.name}</h2>
                    <div className="ms-auto text-muted">Показано: {data.rows.length} (limit {data.filter.limit})</div>
                </div>
            )}
            <CheckForm key={checkParams.toSearch(initial)} initial={initial} loading={resource.loading} onSubmit={submit} />
            {checking && <p className="text-secondary" role="status">Проверяю правило на операциях за период…</p>}
            <LoadState
                resource={resource}
                resetHref={ROUTES.check(ruleId)}
                skeleton={<><BlockSkeleton label="Загружаю проверку" lines={4} /><div className="card"><TableSkeleton label="Загружаю совпадения" columns={CHECK_COLUMNS} rows={5} /></div></>}
            >
                {(result) => <CheckView result={result} />}
            </LoadState>
        </div>
    );
}

interface CheckFormProps {
    initial: CheckParams;
    loading: boolean;
    onSubmit: (params: CheckParams) => void;
}

function CheckForm({ initial, loading, onSubmit }: CheckFormProps): JSX.Element {
    const [dateFrom, setDateFrom] = useState(initial.dateFrom ?? '');
    const [dateTo, setDateTo] = useState(initial.dateTo ?? '');
    const [limit, setLimit] = useState(initial.limit ?? '');
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        onSubmit({ dateFrom: dateFrom.trim() || undefined, dateTo: dateTo.trim() || undefined, limit: limit.trim() || undefined });
    };

    return (
        <form className="card card-body mb-3" onSubmit={submit}>
            <div className="row g-2">
                <div className="col-md-3">
                    <label className="form-label" htmlFor="check-date-from">С даты</label>
                    <input type="date" id="check-date-from" name="dateFrom" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} className="form-control" />
                </div>
                <div className="col-md-3">
                    <label className="form-label" htmlFor="check-date-to">По дату</label>
                    <input type="date" id="check-date-to" name="dateTo" value={dateTo} onChange={(e) => setDateTo(e.target.value)} className="form-control" />
                </div>
                <div className="col-md-2">
                    <label className="form-label" htmlFor="check-limit">Лимит</label>
                    <input type="number" id="check-limit" name="limit" value={limit} onChange={(e) => setLimit(e.target.value)} className="form-control" min={10} max={200} />
                </div>
                <div className="col-md-2 align-self-end">
                    <button type="submit" className="btn btn-primary" disabled={loading}>{loading ? 'Проверяю…' : 'Обновить'}</button>
                </div>
            </div>
        </form>
    );
}
