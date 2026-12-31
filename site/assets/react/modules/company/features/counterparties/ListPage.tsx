import { useEffect, useState } from 'react';
import { formatDecimal } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { navClick } from '@/react/shared/lib/navClick';
import { useArrivedNotice } from '@/react/shared/lib/nextNotice';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { Pagination } from '@/react/shared/ui/Pagination';
import { applyName, LIST_URL, resetName, ROUTES, setArchived } from './counterparties.api';
import type { CounterpartiesPageProps, CounterpartyList, CounterpartyRow } from './counterparties.types';
import { CounterpartyRowView } from './CounterpartyRowView';
import { CounterpartyShell } from './CounterpartyShell';
import { ListEmpty } from './ListEmpty';
import { ListFilters } from './ListFilters';
import { EMPTY, isNarrowed, readState, toSearch } from './listState';

const num = (value: number): string => formatDecimal(String(value), 0);

/** Список контрагентов: отбор и страница — в адресе. */
export function ListPage({ canWrite, csrfToken }: CounterpartiesPageProps): JSX.Element {
    const { state, navigate, hrefFor } = useUrlState(readState, toSearch);
    const url = `${LIST_URL}${toSearch(state)}`;
    const list = useResource<CounterpartyList>(url);
    const [notice, setNotice] = useState<Notice | null>(useArrivedNotice());
    const [busyId, setBusyId] = useState<string | null>(null);
    const [archiving, setArchiving] = useState<CounterpartyRow | null>(null);
    const filtered = { ...EMPTY, limit: state.limit };

    // Сервер показал последнюю существующую страницу (например, строку ушедшей отправили в архив) — адрес за ним.
    const shownPage = list.dataUrl === url ? list.data?.page : undefined;
    useEffect(() => {
        if (shownPage !== undefined && shownPage !== state.page) {
            navigate({ ...state, page: shownPage }, true);
        }
    }, [shownPage, state, navigate]);

    const rename = (item: CounterpartyRow, request: Promise<string>): void => {
        setBusyId(item.id);
        setNotice(null);
        request
            .then((text) => setNotice({ variant: 'success', text }), (error: unknown) => setNotice({ variant: 'warning', text: errorText(error) }))
            // И после отказа: предложение могло устареть.
            .finally(() => { setBusyId(null); list.reload(); });
    };

    return (
        <CounterpartyShell
            title="Контрагенты"
            lead="Организации, ИП и физические лица, с которыми проводятся операции."
            notice={notice}
            onNoticeClose={() => setNotice(null)}
            actions={canWrite && (
                <>
                    <a href={ROUTES.normalize} className="btn btn-outline-secondary"><i className="ti ti-wand me-1" aria-hidden="true" />Нормализовать названия</a>
                    <a href={ROUTES.new} className="btn btn-primary"><i className="ti ti-plus me-1" aria-hidden="true" />Добавить контрагента</a>
                </>
            )}
        >
            <div className="card vf-card mb-4">
                <ListFilters state={state} hrefFor={hrefFor} onChange={(next) => navigate(next)} />
                <LoadState resource={list} inCard resetHref={ROUTES.index} notFound={{ href: ROUTES.index, label: 'К контрагентам' }} skeleton={<BlockSkeleton label="Загружаю контрагентов" lines={8} />}>
                    {(data) => (
                        <>
                            <div className="vf-bar" role="status">
                                {(data.total > 0 || isNarrowed(state)) && `Найдено ${num(data.total)} ${pluralRu(data.total, ['контрагент', 'контрагента', 'контрагентов'])}${data.archivedCount > 0 ? `, из них в архиве ${num(data.archivedCount)}` : ''}`}
                            </div>
                            {data.items.length === 0 ? (
                                <ListEmpty narrowed={isNarrowed(state)} archived={state.archived} canWrite={canWrite} resetHref={hrefFor(filtered)} onReset={navClick(() => navigate(filtered))} />
                            ) : (
                                <div className="table-responsive">
                                    <table className="table card-table table-vcenter vf-table">
                                        <thead className="sticky-top">
                                            <tr>
                                                <th>Наименование</th>
                                                <th>ИНН</th>
                                                <th>КПП</th>
                                                <th>Тип</th>
                                                <th>Статус</th>
                                                <th className="vf-actions"><span className="visually-hidden">Действия</span></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {data.items.map((item) => (
                                                <CounterpartyRowView
                                                    key={item.id}
                                                    item={item}
                                                    canWrite={canWrite}
                                                    busy={busyId !== null}
                                                    onApplyName={() => rename(item, applyName(item.id, csrfToken).then(({ name }) => `Название обновлено: ${name}`))}
                                                    onResetName={() => rename(item, resetName(item.id, csrfToken).then(() => 'Возвращено исходное название'))}
                                                    onArchive={() => setArchiving(item)}
                                                />
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                            {data.total > data.limit && (
                                <div className="card-footer">
                                    <Pagination page={data.page} perPage={data.limit} total={data.total} hrefFor={(page) => hrefFor({ ...state, page })} onPage={(page) => { navigate({ ...state, page }); window.scrollTo({ top: 0 }); }} />
                                </div>
                            )}
                        </>
                    )}
                </LoadState>
            </div>
            {archiving !== null && (
                <ConfirmDialog
                    title={archiving.archived ? 'Вернуть из архива?' : 'Отправить в архив?'}
                    text={archiving.archived
                        ? `${archiving.shownName} снова появится в списках выбора контрагента.`
                        : `${archiving.shownName} пропадёт из списков выбора, но операции и история сохранятся. Вернуть можно здесь же: включите «Показывать архив».`}
                    confirmLabel={archiving.archived ? 'Вернуть' : 'В архив'}
                    busyLabel={archiving.archived ? 'Возвращаю…' : 'Отправляю…'}
                    confirmClass={archiving.archived ? 'btn-primary' : 'btn-danger'}
                    onConfirm={() => setArchived(archiving.id, !archiving.archived, csrfToken).then(() => {
                        setNotice({ variant: 'success', text: archiving.archived ? 'Контрагент возвращён из архива' : 'Контрагент отправлен в архив' });
                        list.reload();
                    })}
                    onClose={() => setArchiving(null)}
                />
            )}
        </CounterpartyShell>
    );
}
