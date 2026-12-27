import { useRef } from 'react';
import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import { pluralRu } from '@/react/shared/format/plural';
import { navClick } from '@/react/shared/lib/navClick';
import { Pagination } from '@/react/shared/ui/Pagination';
import { count } from '../../shared/format';
import { SalesPlanHead } from '../../shared/SalesPlanHead';
import { SalesPlanTabs } from '../../shared/SalesPlanTabs';
import type { ReportPageProps } from './report.types';
import { ReportFilterBar } from './ReportFilterBar';
import { ReportSummary } from './ReportSummary';
import { ReportTable } from './ReportTable';
import { appliedChips, readState } from './state';
import type { ReportScreen } from './useReport';

export interface ReportViewProps extends ReportScreen {
    page: ReportPageProps;
    /** xlsx с текущим отбором. */
    exportHref: string;
    skusUrl: string;
}

/** Вкладка «РнП» в каркасе «Операций ДДС»: шапка, показатели, фильтры, таблица. */
export function ReportView(props: ReportViewProps): JSX.Element {
    const { page, state, report, change, hrefWith } = props;
    const chips = appliedChips(state, page);
    const clearAll = { q: '', channel: '', tags: [], skus: [] };
    const blank = readState('');
    const card = useRef<HTMLDivElement>(null);
    // Новая страница — с начала списка, как после перезагрузки.
    const toPage = (target: number): void => {
        props.setPage(target);
        card.current?.scrollIntoView({ block: 'start' });
    };

    return (
        <>
            <SalesPlanHead lead="План и факт продаж по дню заказа: выполнение, средний чек и валовая прибыль по дням, неделям, месяцам и товарам.">
                {report !== null && (
                    <a className="btn" href={props.exportHref}>
                        <i className="ti ti-download me-1" aria-hidden="true" />
                        Скачать xlsx
                    </a>
                )}
            </SalesPlanHead>

            {report !== null && <ReportSummary report={report} channelLabels={page.channelLabels} />}

            <div className="card cashflow-ops vf-ops mb-4" ref={card}>
                <SalesPlanTabs pages={page.pages} active="report" />
                <ReportFilterBar page={page} state={state} period={props.period} skusUrl={props.skusUrl} onChange={change} hrefWith={hrefWith} />
                <AppliedFilters
                    items={chips.map((chip) => ({ label: chip.label, href: hrefWith(chip.clear), onRemove: () => change(chip.clear) }))}
                    resetHref={hrefWith(clearAll)}
                    onResetAll={() => change(clearAll)}
                />

                <div className="vf-ops-bar" role="status" aria-live="polite">
                    {report !== null && (report.view === 'listings'
                        ? `Найдено ${count(report.total_rows)} ${pluralRu(report.total_rows, ['товар', 'товара', 'товаров'])}`
                        : `Периодов: ${count(report.total_rows)}`)}
                </div>

                {props.error !== null && (
                    <div className="alert alert-danger m-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                        <span>{props.error}</span>
                        {props.invalidFilters
                            ? <a href={hrefWith(blank)} className="btn btn-sm" onClick={navClick(() => change(blank))}>Сбросить фильтры</a>
                            : <button type="button" className="btn btn-sm" disabled={props.loading} onClick={props.reload}>Повторить</button>}
                    </div>
                )}

                {report === null && props.error === null && <div className="vf-ops-empty" role="status">Загрузка…</div>}

                {report !== null && report.total_rows === 0 && !props.loading && (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">Нет плана и продаж под фильтр</div>
                        <div className="vf-ops-empty__hint">{chips.length > 0 ? 'Измените фильтры или сбросьте их.' : 'Выберите другой период или заполните план.'}</div>
                        {chips.length > 0
                            ? <a href={hrefWith(clearAll)} className="btn btn-sm" onClick={navClick(() => change(clearAll))}>Сбросить фильтры</a>
                            : <a href={page.pages.plan} className="btn btn-sm">Перейти к плану</a>}
                    </div>
                )}

                {report !== null && report.total_rows > 0 && (
                    <div
                        className={props.loading ? 'opacity-50' : undefined}
                        aria-busy={props.loading}
                        // Пока грузятся новые строки, прежние недоступны ни мышью, ни с клавиатуры (`inert` нет в типах React 18).
                        ref={(el) => el?.toggleAttribute('inert', props.loading)}
                    >
                        <ReportTable report={report} state={state} channelLabels={page.channelLabels} onChange={change} hrefWith={hrefWith} />
                        {report.view === 'listings' && (
                            <div className="card-footer d-flex align-items-center">
                                <Pagination page={report.page} perPage={report.limit} total={report.total_rows} hrefFor={props.hrefForPage} onPage={toPage} />
                            </div>
                        )}
                    </div>
                )}
            </div>

            <p className="text-secondary small">
                Факт — продажи (выкупы) из заказов дня: заказ относится к дню, когда его сделали. «К дате» — по вчера включительно.
                Последние {page.closeDays} дней «дозревают»: заказы ещё выкупают, провал не подсвечивается.
                Суммы — до СПП; валовая прибыль — продажи минус себестоимость. Заказано, в пути и отменено — справочно, только Ozon.
            </p>
        </>
    );
}
