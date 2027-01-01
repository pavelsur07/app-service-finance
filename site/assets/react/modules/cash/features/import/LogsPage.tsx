import { FieldError } from '@/react/shared/ui/FieldError';
import { useEffect, useId, useState } from 'react';
import type { FormEvent } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { Pagination } from '@/react/shared/ui/Pagination';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import { pageOf, pageParam, paramCodec } from '../auto-rules/common/params';
import type { Params } from '../auto-rules/common/params';
import { dateTimeRu } from '../operations-pages/format';
import { SOURCES } from './import';
import { API_URLS, IMPORT_ROUTES } from './import.api';
import type { Log, LogList } from './import.api';
import { ImportShell } from './ImportShell';

const codec = paramCodec(['source', 'date_from', 'date_to', 'page']);
type LogParams = Params<'source' | 'date_from' | 'date_to' | 'page'>;

/** «Журнал импортов»: 1С, файлы и загрузки из банка. */
export function LogsPage(): JSX.Element {
    const { state, navigate, hrefFor } = useUrlState(codec.read, codec.toSearch);
    const resource = useResource<LogList>(API_URLS.logs(codec.toSearch(state)));
    const link = (page: number): LogParams => ({ ...state, page: pageParam(page) });

    return (
        <ImportShell title="Журнал импортов" lead="Что и когда загружали в операции ДДС.">
            <div className="card">
                <Filters params={state} onApply={navigate} />
                <LoadState resource={resource} skeleton={<BlockSkeleton label="Загружаю журнал" lines={8} />} resetHref={IMPORT_ROUTES.logs} inCard>
                    {(data) => data.items.length === 0 ? <div className="card-body text-center text-secondary">Записей не найдено</div> : (
                        <>
                            <div className="table-responsive position-relative">
                                <table className="table table-vcenter card-table">
                                    <thead><tr><th>Начало</th><th>Источник</th><th>Файл</th><th>Создано</th><th>Уже были</th><th>Пропущено дублей</th><th>Пропущено строк</th><th>Ошибок</th><th>Окончание</th><th><span className="visually-hidden">Действия</span></th></tr></thead>
                                    <tbody>{data.items.map((log) => <Row key={log.id} log={log} />)}</tbody>
                                </table>
                            </div>
                            <div className="card-footer">
                                <Pagination page={pageOf(state.page)} perPage={data.limit} total={data.total} hrefFor={(page) => hrefFor(link(page))} onPage={(page) => { navigate(link(page)); window.scrollTo({ top: 0 }); }} />
                            </div>
                        </>
                    )}
                </LoadState>
            </div>
        </ImportShell>
    );
}

function Row({ log }: { log: Log }): JSX.Element {
    return (
        <tr>
            <td className="text-nowrap">{dateTimeRu(log.started_at)}</td>
            <td>{SOURCES[log.source] ?? log.source}{log.preview && <div className="text-secondary small">Предпросмотр</div>}</td>
            <td className="text-break">{log.file_name ?? '—'}</td>
            <td>{log.created}</td>
            <td>{log.matched}</td>
            <td>{log.duplicates}</td>
            <td>{log.skipped}</td>
            <td>{log.errors}</td>
            <td className="text-nowrap">{log.finished_at === null ? '—' : dateTimeRu(log.finished_at)}</td>
            <td>{log.created > 0 && !log.preview && <a href={IMPORT_ROUTES.assign(log.id)}>Разнести</a>}</td>
        </tr>
    );
}

function Filters({ params, onApply }: { params: LogParams; onApply: (params: LogParams) => void }): JSX.Element {
    const [draft, setDraft] = useState(params);
    const id = useId();
    // «Назад» браузера возвращает и поля.
    useEffect(() => setDraft(params), [params]);
    const reversed = Boolean(draft.date_from && draft.date_to && draft.date_from > draft.date_to);
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (!reversed) {
            onApply({ ...draft, page: '' });
        }
    };
    const date = (name: 'date_from' | 'date_to', label: string): JSX.Element => (
        <div>
            <label className="form-label" htmlFor={`${id}-${name}`}>{label}</label>
            <input id={`${id}-${name}`} type="date" className={reversed ? 'form-control is-invalid' : 'form-control'} aria-invalid={reversed || undefined} aria-describedby={reversed ? `${id}-error` : undefined} value={draft[name] ?? ''} onChange={(e) => setDraft({ ...draft, [name]: e.target.value })} />
        </div>
    );

    return (
        <form className="card-body border-bottom" noValidate onSubmit={submit}>
            <div className="d-flex flex-wrap align-items-end gap-2">
                {date('date_from', 'С')}
                {date('date_to', 'По')}
                <div>
                    <label className="form-label" htmlFor={`${id}-source`}>Источник</label>
                    <select id={`${id}-source`} className="form-select" value={draft.source ?? ''} onChange={(e) => setDraft({ ...draft, source: e.target.value })}>
                        <option value="">Все источники</option>
                        {Object.entries(SOURCES).map(([source, label]) => <option key={source} value={source}>{label}</option>)}
                    </select>
                </div>
                <button type="submit" className="btn btn-primary">Показать</button>
                {(params.date_from || params.date_to || params.source) && <button type="button" className="btn" onClick={() => onApply({})}>Сбросить</button>}
            </div>
            {reversed && <FieldError id={`${id}-error`}>Начало периода не может быть позже окончания.</FieldError>}
        </form>
    );
}
