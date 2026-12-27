import { useRef } from 'react';
import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import { pluralRu } from '@/react/shared/format/plural';
import { navClick } from '@/react/shared/lib/navClick';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { Pagination } from '@/react/shared/ui/Pagination';
import { productChips } from '../../shared/filters';
import { count } from '../../shared/format';
import { SalesPlanHead } from '../../shared/SalesPlanHead';
import { SalesPlanTabs } from '../../shared/SalesPlanTabs';
import type { PlanPageProps } from './plan.types';
import { PlanFilterBar } from './PlanFilterBar';
import { PlanTable } from './PlanTable';
import { exportTooLarge, readState } from './state';
import type { PlanScreen } from './usePlan';

export interface PlanViewProps extends Omit<PlanScreen, 'actions'> {
    page: PlanPageProps;
    /** xlsx с текущим отбором. */
    exportHref: string;
    onFill: () => void;
    onImport: () => void;
}

/** Вкладка «План» в каркасе «Операций ДДС»: шапка с действиями, фильтры, таблица. */
export function PlanView(props: PlanViewProps): JSX.Element {
    const { page, state, plan, selected, change, hrefWith } = props;
    const chips = productChips(state, page);
    const clearAll = { q: '', channel: '', tags: [] };
    const blank = readState('');
    const card = useRef<HTMLDivElement>(null);
    // Новая страница — с начала списка, как после перезагрузки.
    const toPage = (target: number): void => {
        props.setPage(target);
        card.current?.scrollIntoView({ block: 'start' });
    };

    return (
        <>
            <SalesPlanHead lead="План продаж по товарам на месяц: заполните месяц целиком, поправьте дни или загрузите файл.">
                {plan !== null && (
                    <a
                        className="btn"
                        href={props.exportHref}
                        // Ссылка открыла бы ответ-отказ сервера вместо страницы.
                        onClick={(event) => {
                            if (exportTooLarge(plan.total_rows, plan.month, page.maxFileRows)) {
                                event.preventDefault();
                                props.refuse(`Под фильтр попадает больше ${count(page.maxFileRows)} строк «листинг × день». Сузьте фильтр и скачайте план частями.`);
                            }
                        }}
                    >
                        <i className="ti ti-download me-1" aria-hidden="true" />
                        Скачать план
                    </a>
                )}
                {page.canWrite && (
                    <>
                        <button type="button" className="btn" onClick={props.onImport}>
                            <i className="ti ti-upload me-1" aria-hidden="true" />
                            Загрузить план
                        </button>
                        <button type="button" className="btn btn-primary" disabled={plan === null || plan.total_rows === 0 || props.loading} onClick={props.onFill}>Заполнить месяц</button>
                    </>
                )}
            </SalesPlanHead>

            <NoticeBar notice={props.notice} onClose={props.closeNotice} />

            <div className="card cashflow-ops vf-ops mb-4" ref={card}>
                <SalesPlanTabs pages={page.pages} active="plan" />
                <PlanFilterBar page={page} state={state} month={props.month} onChange={change} />
                <AppliedFilters
                    items={chips.map((chip) => ({ label: chip.label, href: hrefWith(chip.clear), onRemove: () => change(chip.clear) }))}
                    resetHref={hrefWith(clearAll)}
                    onResetAll={() => change(clearAll)}
                />

                {selected.size > 0 ? (
                    <div className="vf-ops-bar vf-ops-bar--selection" role="toolbar" aria-label="Действия с выбранными">
                        <span className="vf-ops-bar__count">Выбрано: {selected.size}</span>
                        <button type="button" className="btn btn-sm" disabled={props.loading} onClick={props.onFill}>Заполнить месяц</button>
                        <button type="button" className="btn btn-link" onClick={() => props.select(new Set())}>Снять выбор</button>
                    </div>
                ) : (
                    <div className="vf-ops-bar" role="status" aria-live="polite">
                        {plan !== null && `План на ${plan.month_label} · ${count(plan.total_rows)} ${pluralRu(plan.total_rows, ['листинг', 'листинга', 'листингов'])}`}
                    </div>
                )}

                {props.error !== null && (
                    <div className="alert alert-danger m-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                        <span>{props.error}</span>
                        {props.invalidFilters
                            ? <a href={hrefWith(blank)} className="btn btn-sm" onClick={navClick(() => change(blank))}>Сбросить фильтры</a>
                            : <button type="button" className="btn btn-sm" disabled={props.loading} onClick={props.reload}>Повторить</button>}
                    </div>
                )}

                {plan === null && props.error === null && <div className="vf-ops-empty" role="status">Загрузка…</div>}

                {plan !== null && plan.total_rows === 0 && !props.loading && (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">{chips.length > 0 ? 'Листинги не найдены' : 'Пока нет листингов Ozon и Wildberries'}</div>
                        <div className="vf-ops-empty__hint">{chips.length > 0 ? 'Измените фильтры или сбросьте их.' : 'Они появятся после загрузки данных маркетплейса.'}</div>
                        {chips.length > 0 && <a href={hrefWith(clearAll)} className="btn btn-sm" onClick={navClick(() => change(clearAll))}>Сбросить фильтры</a>}
                    </div>
                )}

                {plan !== null && plan.total_rows > 0 && (
                    <div
                        className={props.loading ? 'opacity-50' : undefined}
                        aria-busy={props.loading}
                        // Пока грузятся новые строки, прежние недоступны ни мышью, ни с клавиатуры (`inert` нет в типах React 18).
                        ref={(el) => el?.toggleAttribute('inert', props.loading)}
                    >
                        <PlanTable
                            plan={plan}
                            channelLabels={page.channelLabels}
                            canWrite={page.canWrite}
                            selected={selected}
                            onSelect={props.select}
                            onOpen={props.openListing}
                            hrefForListing={props.hrefForListing}
                        />
                        <div className="card-footer d-flex align-items-center">
                            <Pagination page={plan.page} perPage={plan.limit} total={plan.total_rows} hrefFor={props.hrefForPage} onPage={toPage} />
                        </div>
                    </div>
                )}
            </div>

            <p className="text-secondary small">
                План — продажи (выкупы) по дню заказа. Средний чек — до СПП. Валовая прибыль — продажи минус себестоимость единицы × шт.
                План по дням — по ссылке на товаре (боковая панель) или файлом: «Скачать план» → «Загрузить план».
            </p>
        </>
    );
}
