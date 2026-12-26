import { SearchBox } from '@/react/shared/filters/SearchBox';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { Pagination } from '@/react/shared/ui/Pagination';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { pluralRu } from '@/react/shared/format/plural';
import { OptionPill } from '../common/OptionPill';
import { kinds, type ChargeType } from '../common/kinds';
import type { ChargeTypePage, ChargeTypesPageProps, Notice } from './chargeTypes.types';
import type { ListState } from './filters';
import { ROUTES } from './chargeTypes.api';
import '../common/deals.css';

interface Props {
    props: ChargeTypesPageProps;
    state: ListState;
    data: ChargeTypePage | null;
    error: string | null;
    notice: Notice | null;
    busy: boolean;
    toggle: (item: ChargeType, undo?: boolean) => void;
    close: () => void;
    filter: (patch: Partial<ListState>) => void;
    reset: () => void;
    retry: () => void;
    pageHref: (n: number) => string;
    onPage: (n: number) => void;
}
export function ChargeTypesView({
    props,
    state,
    data,
    error,
    notice,
    busy,
    toggle,
    close,
    filter,
    reset,
    retry,
    pageHref,
    onPage,
}: Props) {
    const { canWrite, costSettings, canFinanceWrite } = props;
    const expenses = new Map(costSettings?.categories.filter((c) => c.flow === 'EXPENSE').map((c) => [c.id, c.name]));
    const mapping = costSettings?.expenseMappings ?? {};
    const rows = data?.items ?? [];
    const missing = Object.entries(costSettings?.typeNames ?? {})
        .filter(([id]) => !expenses.has(mapping[id]))
        .map(([id, name]) => ({ id, name }));
    const active = data?.counts.active ?? 0,
        inactive = data?.counts.inactive ?? 0,
        total = active + inactive;
    const tabs = [
        { key: '1', label: 'Активные', n: active },
        { key: '0', label: 'Отключённые', n: inactive },
        { key: '', label: 'Все', n: total },
    ];
    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <ol className="breadcrumb">
                        <li className="breadcrumb-item">Сделки</li>
                        <li className="breadcrumb-item active">Типы расходов</li>
                    </ol>
                    <h1>Типы расходов</h1>
                    <p className="vf-ops-head__lead">
                        Справочник прямых расходов сделки: товары, материалы, услуги и работы. Статья ОПиУ задаётся по
                        умолчанию — в конкретной сделке её можно заменить.
                    </p>
                </div>
                {canWrite && (
                    <a href={ROUTES.new} className="btn btn-primary">
                        <i className="ti ti-plus me-1" />
                        Создать тип
                    </a>
                )}
            </div>
            {notice?.undo ? (
                <div className="alert alert-success d-flex gap-3" role="status">
                    {notice.text}
                    <button
                        className="btn btn-link p-0"
                        disabled={busy}
                        onClick={() => notice.undo && toggle(notice.undo, true)}
                    >
                        Отменить
                    </button>
                    <button className="btn-close ms-auto" aria-label="Закрыть" onClick={close} />
                </div>
            ) : (
                <NoticeBar notice={notice} onClose={close} />
            )}
            {missing.length > 0 && (
                <div className="alert alert-warning vf-ct-alert">
                    <i className="ti ti-alert-triangle" />
                    <div>
                        <b>
                            Статья ОПиУ удалена у {missing.length === 1 ? 'типа' : 'типов'}{' '}
                            {missing.map((t) => '«' + t.name + '»').join(', ')}.
                        </b>{' '}
                        Выберите другую в карточке типа — иначе её придётся указывать в каждой сделке.{' '}
                        {canWrite && canFinanceWrite && missing.length === 1 && (
                            <a href={ROUTES.edit(missing[0].id)}>Открыть тип</a>
                        )}
                    </div>
                </div>
            )}
            <div className="card vf-ct vf-dl cashflow-ops vf-ops">
                <div className="vf-dl-bar">
                    <SearchBox
                        key={state.q}
                        placeholder="Название или код"
                        ariaLabel="Название или код"
                        value={state.q}
                        onSubmit={(q) => filter({ q })}
                    />
                    <OptionPill
                        name="Вид"
                        options={kinds}
                        allLabel="Все виды"
                        value={state.kind}
                        onSelect={(kind) => filter({ kind })}
                    />
                    <div className="vf-seg vf-dl-tabs" role="group" aria-label="Статус">
                        {tabs.map((t) => (
                            <button
                                key={t.key}
                                aria-pressed={t.key === state.isActive}
                                className={t.key === state.isActive ? 'active' : ''}
                                onClick={() => filter({ isActive: t.key })}
                            >
                                {t.label} <span className="vf-dl-n">{data ? t.n : '…'}</span>
                            </button>
                        ))}
                    </div>
                    {data && (
                        <span>
                            {total} {pluralRu(total, ['тип', 'типа', 'типов'])}
                        </span>
                    )}
                    {(state.q || state.kind) && (
                        <button className="btn btn-link" onClick={reset}>
                            Сбросить
                        </button>
                    )}
                </div>
                {error && (
                    <div role="alert" className="alert alert-danger">
                        {error}
                        <button className="btn btn-sm ms-2" onClick={retry}>
                            Повторить
                        </button>
                    </div>
                )}
                {!data && busy && (
                    <div className="table-responsive">
                        <TableSkeleton label="Загрузка типов" columns={['Название', 'Код', 'Вид', 'Статус']} />
                    </div>
                )}
                {data && !rows.length && (
                    <div className="vf-ops-empty">
                        {!total && !state.q && !state.kind ? 'Типов расходов пока нет' : 'Типы расходов не найдены'}
                    </div>
                )}
                {!!rows.length && (
                    <div
                        className={'table-responsive' + (busy ? ' opacity-50' : '')}
                        aria-busy={busy}
                        ref={(el) => el?.toggleAttribute('inert', busy)}
                    >
                        <table className="table card-table table-vcenter">
                            <thead>
                                <tr>
                                    <th>Название</th>
                                    <th>Код</th>
                                    <th>Вид</th>
                                    {costSettings && <th className="vf-ct-c-cat">Статья ОПиУ по умолчанию</th>}
                                    <th>Статус</th>
                                    {canWrite && <th />}
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((item) => {
                                    const { id, name, code, is_active: on } = item;
                                    const kind = kinds.find((k) => k.id === item.kind);
                                    const cat = mapping[id];
                                    return (
                                        <tr
                                            key={id}
                                            data-charge-type={id}
                                            className={'vf-ct-row' + (on ? '' : ' is-off text-muted')}
                                        >
                                            <td>
                                                {canWrite ? (
                                                    <a href={ROUTES.edit(id)} className="vf-ct-name">
                                                        {name}
                                                    </a>
                                                ) : (
                                                    name
                                                )}
                                            </td>
                                            <td>
                                                <code className="vf-ct-code">{code}</code>
                                            </td>
                                            <td className="vf-ct-c-kind">
                                                <span className="vf-ct-kind">
                                                    <i className={'ti ' + kind?.icon} />
                                                    {kind?.label}
                                                </span>
                                            </td>
                                            {costSettings && (
                                                <td>
                                                    {!cat ? (
                                                        <span className="vf-ct-cat is-none">Выбирать при проведении</span>
                                                    ) : (
                                                        (expenses.get(cat) ?? (
                                                            <>
                                                                <span className="vf-ct-cat is-bad">Статья удалена</span>
                                                                {canWrite && canFinanceWrite && (
                                                                    <a className="vf-ct-fix" href={ROUTES.edit(id)}>
                                                                        Выбрать
                                                                    </a>
                                                                )}
                                                            </>
                                                        ))
                                                    )}
                                                </td>
                                            )}
                                            <td>
                                                <span
                                                    className={'badge vf-status ' + (on ? 'bg-green-lt' : 'bg-secondary-lt')}
                                                >
                                                    {on ? 'Активен' : 'Отключён'}
                                                </span>
                                            </td>
                                            {canWrite && (
                                                <td className="vf-dl-act">
                                                    <DropdownMenu
                                                        ariaLabel={'Действия ' + name}
                                                        label={<i className="ti ti-dots" />}
                                                        buttonClassName="btn vf-ops-icon"
                                                    >
                                                        {(dismiss) => (
                                                            <>
                                                                <a className="dropdown-item" href={ROUTES.edit(id)}>
                                                                    Изменить
                                                                </a>
                                                                <button
                                                                    type="button"
                                                                    className="dropdown-item"
                                                                    onClick={() => {
                                                                        dismiss();
                                                                        toggle(item);
                                                                    }}
                                                                >
                                                                    {on ? 'Отключить' : 'Включить'}
                                                                </button>
                                                            </>
                                                        )}
                                                    </DropdownMenu>
                                                </td>
                                            )}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
                {data && data.total > data.limit && (
                    <div className="card-footer">
                        <Pagination
                            page={state.page}
                            perPage={data.limit}
                            total={data.total}
                            hrefFor={pageHref}
                            onPage={onPage}
                        />
                    </div>
                )}
            </div>
            <div className="text-muted small mt-3">
                <p>
                    Статья по умолчанию подставляется в расход сделки — там её можно заменить. «Выбирать при проведении» —
                    статью укажут в сделке.
                </p>
                Отключённый тип не предлагается в новых расходах, старые сделки не меняются.
            </div>
        </>
    );
}
