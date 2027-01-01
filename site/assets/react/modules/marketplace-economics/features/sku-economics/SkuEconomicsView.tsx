import { LoadingState } from '@/react/shared/ui/EmptyState';
import { useRef } from 'react';
import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import { navClick } from '@/react/shared/lib/navClick';
import { Pagination } from '@/react/shared/ui/Pagination';
import { SkuFilterBar } from './SkuFilterBar';
import { SkuKpi } from './SkuKpi';
import { SkuTable } from './SkuTable';
import { num, pct } from './format';
import { appliedChips, readState } from './state';
import type { FilterRefs } from './state';
import type { SkuEconomicsRoutes, SkuReport } from './sku-economics.types';
import type { SkuEconomicsState } from './useSkuEconomics';

export interface SkuEconomicsViewProps extends SkuEconomicsState {
    routes: SkuEconomicsRoutes;
    refs: FilterRefs;
    /** xlsx с текущим отбором. */
    exportHref: string;
    /** Вкладка «Динамика» с теми же фильтрами. */
    dynamicsHref: string;
    /** Право «Самовыкупы»: вкладка, переключатель вида и пояснение о самовыкупах. */
    selfBuyoutsAllowed: boolean;
}

/** Страница «Экономика SKU», вкладка «По SKU (NEW)»: шапка, вкладки, фильтры, пояснения, таблица. */
export function SkuEconomicsView(props: SkuEconomicsViewProps): JSX.Element {
    const { state, report, routes, change, hrefWith } = props;
    const connectionLabels = report?.connection_labels ?? {};
    const chips = appliedChips(state, props.refs, connectionLabels);
    const clearAll = chips.reduce((patch, chip) => ({ ...patch, ...chip.clear }), {});
    const blank = readState('');
    const tableTop = useRef<HTMLDivElement | null>(null);
    // Новая страница — с начала таблицы, как после перезагрузки.
    const toPage = (page: number): void => {
        props.setPage(page);
        tableTop.current?.scrollIntoView({ block: 'start' });
    };
    const tabs = [
        // Тот же список у Twig-вкладок: templates/marketplace_economics/_tabs.html.twig
        { label: 'По SKU (NEW)', href: hrefWith({}), active: true },
        { label: 'По SKU', href: routes.legacyReport, active: false },
        { label: 'Динамика', href: props.dynamicsHref, active: false },
        { label: 'ОПиУ', href: routes.plProjection, active: false },
        { label: 'Качество данных', href: routes.quality, active: false },
        ...(props.selfBuyoutsAllowed ? [{ label: 'Самовыкупы', href: routes.selfBuyouts, active: false }] : []),
    ];

    return (
        <>
            <div className="vf-page-head">
                {/* Тот же заголовок у Twig-вкладок: templates/marketplace_economics/_head.html.twig */}
                <div className="vf-page-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Маркетплейсы</li>
                            <li className="breadcrumb-item active" aria-current="page">Экономика SKU</li>
                        </ol>
                    </nav>
                    <h1>Экономика SKU</h1>
                    <p className="vf-page-head__lead">Прибыль по каждому товару на маркетплейсах: выручка, себестоимость, расходы площадки и реклама — от СМ1 до СМ3.</p>
                </div>
                <div className="btn-list d-print-none">
                    {report?.has_data && (
                        <a className="btn" href={props.exportHref}>
                            <i className="ti ti-download me-1" aria-hidden="true" />
                            Скачать xlsx
                        </a>
                    )}
                </div>
            </div>

            <div className="card mb-3">
                <div className="card-header">
                    <nav aria-label="Отчёт">
                        <ul className="nav nav-tabs card-header-tabs">
                            {tabs.map((tab) => (
                                <li key={tab.label} className="nav-item">
                                    <a className={tab.active ? 'nav-link active' : 'nav-link'} href={tab.href} aria-current={tab.active ? 'page' : undefined}>{tab.label}</a>
                                </li>
                            ))}
                        </ul>
                    </nav>
                </div>
                <SkuFilterBar
                    state={state}
                    period={props.period}
                    refs={props.refs}
                    channels={report?.channels ?? []}
                    connections={report?.connections ?? []}
                    connectionLabels={connectionLabels}
                    connectionsHref={routes.connections}
                    selfBuyoutsAllowed={props.selfBuyoutsAllowed}
                    onChange={change}
                    hrefWith={hrefWith}
                />
                <AppliedFilters
                    items={chips.map((chip) => ({ label: chip.label, href: hrefWith(chip.clear), onRemove: () => change(chip.clear) }))}
                    resetHref={hrefWith(clearAll)}
                    onResetAll={() => change(clearAll)}
                />
            </div>

            {props.error !== null && (
                <div className="alert alert-danger mb-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                    <span>{props.error}</span>
                    {props.invalidFilters
                        ? <a href={hrefWith(blank)} className="btn btn-sm" onClick={navClick(() => change(blank))}>Сбросить фильтры</a>
                        : <button type="button" className="btn btn-sm" disabled={props.loading} onClick={props.reload}>Повторить</button>}
                </div>
            )}

            {report === null && props.error === null && <LoadingState />}

            {report !== null && !report.has_data && (
                <div className="alert alert-info mb-3" role="status">
                    <div className="d-block">
                        <p className="mb-0">
                            Кабинеты компании ещё не переведены на новый контур данных. Пока пользуйтесь{' '}
                            <a href={routes.legacyReport}>прежним отчётом</a>.
                        </p>
                    </div>
                </div>
            )}

            {report !== null && report.has_data && (
                // Пока грузится новый отбор, прежняя таблица приглушена и недоступна.
                <div
                    className={props.loading ? 'opacity-50' : undefined}
                    aria-busy={props.loading}
                    ref={(el) => {
                        tableTop.current = el;
                        el?.toggleAttribute('inert', props.loading);
                    }}
                >
                    <SkuKpi report={report} allocated={props.allocated} />
                    <Notes report={report} allocated={props.allocated} selfBuyouts={props.selfBuyouts} selfBuyoutsAllowed={props.selfBuyoutsAllowed} listingsHref={routes.listings} selfBuyoutsHref={routes.selfBuyouts} />
                    <SkuTable
                        report={report}
                        allocated={props.allocated}
                        selfBuyouts={props.selfBuyouts}
                        state={state}
                        hidden={props.hidden}
                        channelLabels={props.refs.channelLabels}
                        onChange={change}
                        hrefWith={hrefWith}
                        onToggleColumn={props.toggleColumn}
                    />
                    {report.groups === null && report.total_rows > 0 && (
                        <div className="card card-body mt-3">
                            <Pagination page={report.page} perPage={report.limit} total={report.total_rows} hrefFor={props.hrefForPage} onPage={toPage} />
                        </div>
                    )}
                </div>
            )}
        </>
    );
}

interface NotesProps {
    report: SkuReport;
    allocated: boolean;
    selfBuyouts: boolean;
    selfBuyoutsAllowed: boolean;
    listingsHref: string;
    selfBuyoutsHref: string;
}

/** Пояснения над таблицей: как разнесены затраты без товара и что входит в цифры. */
function Notes({ report, allocated, selfBuyouts, selfBuyoutsAllowed, listingsHref, selfBuyoutsHref }: NotesProps): JSX.Element {
    return (
        <div className="mb-3">
            <details className="mb-1">
                <summary className="text-primary mb-1">Как считаются показатели</summary>
                <p className="small mb-1">
                    {allocated ? (
                        <>
                            Расходы без товара распределяются за каждый день. Доставка до покупателя — по отгруженным штукам,
                            хранение — по остаткам. Если этих данных нет, используется выручка. Клики и заказы распределяются
                            по рекламной статистике, прочие расходы — по выручке. Остаток виден в строке «Нераспределено».
                        </>
                    ) : (
                        <>
                            В строках товаров учтены только свои расходы. Расходы без товара остаются в строке
                            «Нераспределено». Общий итог кабинета сохраняется.
                        </>
                    )}
                </p>
                <p className="small mb-1">
                    Возвраты уже учтены в выручке. Суммы на единицу рассчитаны по проданным штукам за вычетом возвратов.
                    НДС рассчитан с выручки с СПП до исключения самовыкупов по ставке каждого месяца. Уровни СМ — без НДС, проценты — от выручки до СПП.
                    Подписки и прочее продвижение входят в СМ2, хранение и штрафы — в СМ3. ДРР и CAC учитывают всё продвижение.
                    Нажмите на сумму в колонке «Затраты МП», чтобы увидеть статьи.
                </p>
                {selfBuyoutsAllowed && (
                    <p className="small mb-1">
                        {selfBuyouts ? (
                            <>
                                Самовыкупы уменьшают количество продаж, выручку до СПП и справочную СПП. Себестоимость восстанавливается.
                                НДС и расходы площадки остаются в своих статьях. СМ2 уменьшают вознаграждение агента и стоимость невозвращённого товара.
                                В продвижение и ДРР входят только расходы на рекламные выкупы. Отметить самовыкупы можно на вкладке{' '}
                                <a href={selfBuyoutsHref}>«Самовыкупы»</a>.
                            </>
                        ) : (
                            <>Вид «Как в отчёте МП»: самовыкупы учтены как обычные продажи.</>
                        )}
                    </p>
                )}
            </details>
            <p className="text-secondary small mb-0">
                Дней в витрине — {num(report.days)}.{' '}
                {report.days_without_cost_price > 0 && <>Дней без себестоимости — {num(report.days_without_cost_price)}. Для товаров без цены учтён ноль.{' '}</>}
                Реклама по SKU за последние два дня предварительная.
            </p>
            {report.stock_notes.length > 0 && (
                <p className="text-secondary small mb-0">
                    {report.stock_notes.join(' ')} Итоги по известным остаткам. Стоимость рассчитана по цене на конец периода.
                </p>
            )}
            {report.group_by === 'tag' && (
                <p className="text-secondary small mb-0">
                    По тегам листингов: листинг с несколькими тегами входит в каждую свою группу целиком,
                    поэтому сумма групп может быть больше итога. «Итого» — каждый листинг один раз.
                    Назначить теги — в <a href={listingsHref}>реестре листингов</a>.
                </p>
            )}
            {report.group_by === 'category' && (
                <p className="text-secondary small mb-0">
                    По категориям листингов: у листинга одна категория, поэтому суммы категорий складываются в итог.
                    Доля выручки с категорией: {pct(report.categorized_revenue_share)}.
                    Назначить категории — в <a href={`${listingsHref}?category=none`}>реестре листингов</a>.
                </p>
            )}
        </div>
    );
}
