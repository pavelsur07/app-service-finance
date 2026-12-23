import { useState } from 'react';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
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
import { useResource } from '@/react/shared/lib/useResource';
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
    const [limit, setLimit] = useState(initial.limit ?? '');
    const from = initial.dateFrom ?? '';
    const to = initial.dateTo ?? '';
    const validLimit = limit === '' || (Number.isInteger(Number(limit)) && Number(limit) >= 10 && Number(limit) <= 200);
    const apply = (dateFrom: string, dateTo: string): void => {
        onSubmit({ dateFrom: dateFrom || undefined, dateTo: dateTo || undefined, limit: limit.trim() || undefined });
    };
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        apply(from, to);
    };

    return (
        <div className="card card-body mb-3">
            <div className="d-flex flex-wrap align-items-end gap-3">
                <div>
                    <label className="form-label">Период</label>
                    <PeriodFilter from={from} to={to} onChange={apply} onReset={() => apply('', '')} resetLabel="По умолчанию" maxDays={366} disabled={loading || !validLimit} />
                </div>
                <form className="d-flex flex-wrap align-items-end gap-2" onSubmit={submit}>
                    <div>
                        <label className="form-label" htmlFor="check-limit">Лимит</label>
                        <input type="number" id="check-limit" name="limit" value={limit} onChange={(e) => setLimit(e.target.value)} className={`form-control${validLimit ? '' : ' is-invalid'}`} aria-invalid={!validLimit} min={10} max={200} />
                        {!validLimit && <div className="invalid-feedback">Лимит 10–200.</div>}
                    </div>
                    <button type="submit" className="btn btn-primary" disabled={loading}>{loading ? 'Проверяю…' : 'Обновить'}</button>
                </form>
            </div>
        </div>
    );
}
