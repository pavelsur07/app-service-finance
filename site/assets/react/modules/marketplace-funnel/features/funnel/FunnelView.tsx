import { useRef } from 'react';
import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import { formatDecimal } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { navClick } from '@/react/shared/lib/navClick';
import { Pagination } from '@/react/shared/ui/Pagination';
import { FunnelFilterBar } from './FunnelFilterBar';
import { FunnelTable } from './FunnelTable';
import type { FunnelLabels } from './funnel.types';
import { appliedChips, readState } from './state';
import type { FunnelScreen } from './useFunnel';

export interface FunnelViewProps extends FunnelScreen, FunnelLabels {
    /** xlsx с текущим отбором. */
    exportHref: string;
}

const count = (value: number): string => formatDecimal(String(value), 0);

/** Экран «Воронка продаж» в каркасе «Операций ДДС»: шапка, фильтры, итоговая полоса, таблица. */
export function FunnelView(props: FunnelViewProps): JSX.Element {
    const { state, report, change, hrefWith, channelLabels, sourceLabels } = props;
    const chips = appliedChips(state, { channelLabels, sourceLabels });
    const clearAll = chips.reduce((patch, chip) => ({ ...patch, ...chip.clear }), {});
    const blank = readState('');
    const card = useRef<HTMLDivElement>(null);
    // Новая страница — с начала списка, как после перезагрузки.
    const toPage = (page: number): void => {
        props.setPage(page);
        card.current?.scrollIntoView({ block: 'start' });
    };
    // Дней нет совсем — маркетплейс их не отдал; дни есть, а строк нет — пусто по отбору.
    const noDays = report !== null && report.days + report.unavailable_days === 0;

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Маркетплейсы</li>
                            <li className="breadcrumb-item active" aria-current="page">Воронка продаж</li>
                        </ol>
                    </nav>
                    <h1>Воронка продаж</h1>
                    <p className="vf-ops-head__lead">Путь покупателя по каждому товару: показы, переходы в карточку, корзины, заказы и выкупы.</p>
                </div>
                <div className="btn-list d-print-none">
                    {report !== null && report.total_rows > 0 && (
                        <a className="btn" href={props.exportHref}>
                            <i className="ti ti-download me-1" aria-hidden="true" />
                            Скачать xlsx
                        </a>
                    )}
                </div>
            </div>

            <div className="card cashflow-ops vf-ops mb-4" ref={card}>
                <FunnelFilterBar
                    state={state}
                    period={props.period}
                    channels={report?.channels ?? []}
                    sources={report?.sources ?? []}
                    channelLabels={channelLabels}
                    sourceLabels={sourceLabels}
                    onChange={change}
                    hrefWith={hrefWith}
                />
                <AppliedFilters
                    items={chips.map((chip) => ({ label: chip.label, href: hrefWith(chip.clear), onRemove: () => change(chip.clear) }))}
                    resetHref={hrefWith(clearAll)}
                    onResetAll={() => change(clearAll)}
                />

                <div className="vf-ops-bar" role="status" aria-live="polite">
                    {report !== null && !noDays && (
                        <>
                            <span>Найдено {count(report.total_rows)} {pluralRu(report.total_rows, ['товар', 'товара', 'товаров'])}</span>
                            <span>Кабинето-дней с данными: {count(report.days)}</span>
                            {report.unavailable_days > 0 && <span>{count(report.unavailable_days)} дн. без данных: маркетплейс не отдаёт воронку по тарифу кабинета</span>}
                        </>
                    )}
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
                        <div className="vf-ops-empty__title">{noDays ? 'Данных воронки за период нет' : 'Нет товаров с данными воронки за период'}</div>
                        <div className="vf-ops-empty__hint">
                            {noDays ? 'Маркетплейс ещё не отдал эти дни либо кабинет не подключён.' : chips.length > 0 ? 'Измените фильтры или сбросьте их.' : 'Выберите другой период.'}
                        </div>
                        {chips.length > 0 && <a href={hrefWith(clearAll)} className="btn btn-sm" onClick={navClick(() => change(clearAll))}>Сбросить фильтры</a>}
                    </div>
                )}

                {report !== null && report.total_rows > 0 && (
                    <>
                        <div
                            className={props.loading ? 'table-responsive opacity-50' : 'table-responsive'}
                            aria-busy={props.loading}
                            // Пока грузятся новые строки, прежние недоступны ни мышью, ни с клавиатуры (`inert` нет в типах React 18).
                            ref={(el) => el?.toggleAttribute('inert', props.loading)}
                        >
                            <FunnelTable report={report} state={state} channelLabels={channelLabels} onChange={change} hrefWith={hrefWith} />
                        </div>
                        <div className="card-footer d-flex align-items-center">
                            <Pagination page={report.page} perPage={report.limit} total={report.total_rows} hrefFor={props.hrefForPage} onPage={toPage} />
                        </div>
                    </>
                )}
            </div>

            <p className="text-secondary small">
                Проценты под числом — конверсия из предыдущей ступени. У WB нет общих показов и возвратов: первая ступень —
                переходы в карточку, поэтому в «Итого» показы и возвраты — только Ozon. Выкупы и отмены относятся к дню заказа
                и дозревают.
                {state.source === 'search' && ' Из поиска — только WB с подпиской «Джем»: переходы в карточку, корзины и заказы; это часть общих переходов, не отдельные продажи.'}
            </p>
        </>
    );
}
