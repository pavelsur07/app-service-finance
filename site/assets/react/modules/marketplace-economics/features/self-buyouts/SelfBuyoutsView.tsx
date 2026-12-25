import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { Amount } from '@/react/shared/ui/Amount';
import { Pagination } from '@/react/shared/ui/Pagination';
import { SelfBuyoutHints } from './SelfBuyoutHints';
import { day } from './format';
import { listingTitle, matchedText } from './selfBuyouts';
import type { SelfBuyout, SelfBuyoutHint, SelfBuyoutsRoutes } from './self-buyouts.types';
import type { SelfBuyoutsState } from './useSelfBuyouts';

export interface SelfBuyoutsViewProps extends Pick<SelfBuyoutsState, 'hints' | 'period' | 'page' | 'loading' | 'error' | 'invalid' | 'setPeriod' | 'setPage' | 'hrefForPage' | 'reload'> {
    routes: SelfBuyoutsRoutes;
    canWrite: boolean;
    channelLabels: Readonly<Record<string, string>>;
    onAdd: () => void;
    onMark: (hint: SelfBuyoutHint) => void;
    onImport: () => void;
    onHistory: () => void;
    onEdit: (row: SelfBuyout) => void;
    onDelete: (row: SelfBuyout) => void;
}

/** Вкладка «Самовыкупы» раздела «Экономика SKU»: отметки «N штук товара в дату» за период. */
export function SelfBuyoutsView(props: SelfBuyoutsViewProps): JSX.Element {
    const { routes, page, canWrite } = props;
    const tabs = [
        { label: 'По SKU', href: routes.sku, active: false },
        { label: 'Динамика', href: routes.dynamics, active: false },
        { label: 'ОПиУ', href: routes.plProjection, active: false },
        { label: 'Качество данных', href: routes.quality, active: false },
        { label: 'Самовыкупы', href: '', active: true },
    ];
    const pending = page?.items.some((row) => row.pending) ?? false;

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
                    <button type="button" className="btn" onClick={props.onHistory}>
                        <i className="ti ti-history me-1" aria-hidden="true" />
                        Журнал изменений
                    </button>
                    {canWrite && (
                        <>
                            <a className="btn" href={routes.template} download>
                                <i className="ti ti-file-spreadsheet me-1" aria-hidden="true" />
                                Шаблон xlsx
                            </a>
                            <button type="button" className="btn" onClick={props.onImport}>
                                <i className="ti ti-upload me-1" aria-hidden="true" />
                                Загрузить файл
                            </button>
                            <button type="button" className="btn btn-primary" onClick={props.onAdd}>
                                <i className="ti ti-plus me-1" aria-hidden="true" />
                                Добавить
                            </button>
                        </>
                    )}
                </div>
            </div>

            <div className="card mb-3">
                <div className="card-header">
                    <nav aria-label="Отчёт">
                        <ul className="nav nav-tabs card-header-tabs">
                            {tabs.map((tab) => (
                                <li key={tab.label} className="nav-item">
                                    {tab.active
                                        ? <span className="nav-link active" aria-current="page">{tab.label}</span>
                                        : <a className="nav-link" href={tab.href}>{tab.label}</a>}
                                </li>
                            ))}
                        </ul>
                    </nav>
                </div>
                <div className="vf-card-bar d-print-none">
                    <div className="vf-card-bar__row">
                        <PeriodFilter from={props.period.from} to={props.period.to} onChange={props.setPeriod} maxDays={366} />
                    </div>
                </div>
            </div>

            <details className="mb-3">
                <summary className="text-primary mb-1">Как учитываются самовыкупы</summary>
                <p className="small mb-1">
                    Отметьте, сколько штук товара выкуплено в день, — номер заказа не нужен. Укажите цену продажи, если в этот день
                    товар продавали по разным ценам: тогда из продаж выносятся выручка, СПП и комиссия именно этой продажи. Без цены
                    выносится средняя доля дня. Логистика и эквайринг, которые нельзя связать с продажей, делятся по штукам, а себестоимость сторнируется. Стоимость самовыкупа — расходы площадки
                    по выкупу, разница оплаты, НДС и вознаграждение агента, а если товар не вернулся — его себестоимость. Она входит
                    в продвижение и СМ2. Учитывается не больше штук, чем продано в этот день.
                </p>
                <p className="small mb-1">
                    Расходы без товара, разнесённые на него (реклама, подписки, логистика, хранение), делятся по штукам: доля
                    самовыкупленных штук тоже входит в стоимость самовыкупа. СМ3 товара от этого не меняется.
                </p>
                <p className="small mb-1">
                    Продажи дешевле 20 % обычной цены товара мы показываем в блоке «Похоже на самовыкуп». Обычная цена — середина
                    цен за период и 60 дней до него, поэтому выкупы с небольшой скидкой и товары, которые продавались в основном
                    самовыкупами, туда не попадут: отметьте их сами.
                </p>
                <p className="small mb-0">
                    Вид «Как в отчёте МП» во вкладке «По SKU» показывает самовыкупы обычными продажами. ОПиУ компании не меняется.
                </p>
            </details>

            {props.error !== null && (
                <div className="alert alert-danger mb-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                    <span>{props.error}</span>
                    {!props.invalid && <button type="button" className="btn btn-sm" disabled={props.loading} onClick={props.reload}>Повторить</button>}
                </div>
            )}

            <SelfBuyoutHints hints={props.hints} canWrite={canWrite} channelLabels={props.channelLabels} onMark={props.onMark} />

            {page === null && props.error === null && <div className="vf-ops-empty" role="status">Загрузка…</div>}

            {page !== null && (
                <div className={props.loading ? 'opacity-50' : undefined} aria-busy={props.loading}>
                    {pending && (
                        <p className="text-secondary small mb-2" role="status">
                            Экономика дней с новыми отметками пересчитывается — обычно до 15 минут. Обновите страницу позже.
                        </p>
                    )}
                    <div className="card">
                        {page.items.length === 0 ? (
                            <div className="card-body text-secondary">
                                За период отметок нет.{canWrite && ' Добавьте самовыкуп вручную или загрузите файл.'}
                            </div>
                        ) : (
                            <div className="table-responsive">
                                <table className="table table-vcenter card-table">
                                    <thead>
                                        <tr>
                                            <th>Дата</th>
                                            <th>Товар</th>
                                            <th className="text-end">Штук</th>
                                            <th className="text-end">Цена продажи, ₽</th>
                                            <th>В экономике</th>
                                            <th className="text-end">Вознаграждение, ₽</th>
                                            <th>Товар вернулся</th>
                                            {canWrite && <th className="w-1"><span className="visually-hidden">Действия</span></th>}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {page.items.map((row) => {
                                            const { title, meta } = listingTitle(row.listing, props.channelLabels);
                                            const matched = matchedText(row);

                                            return (
                                                <tr key={row.id}>
                                                    <td className="text-nowrap">{day(row.date)}</td>
                                                    <td>
                                                        <div>{title}</div>
                                                        {meta !== '' && <div className="text-secondary small">{meta}</div>}
                                                    </td>
                                                    <td className="text-end">{row.quantity}</td>
                                                    <td className="text-end">{row.sale_price === null ? <span className="text-secondary">средняя</span> : <Amount value={row.sale_price} />}</td>
                                                    <td className={matched.warn ? 'text-warning' : 'text-secondary'}>{matched.text}</td>
                                                    <td className="text-end"><Amount value={row.agent_fee} /></td>
                                                    <td>{row.goods_returned ? 'да' : 'нет'}</td>
                                                    {canWrite && (
                                                        <td className="text-nowrap">
                                                            {row.listing !== null && (
                                                                <button type="button" className="btn btn-sm btn-ghost-secondary" aria-label={`Изменить: ${title}, ${day(row.date)}`} onClick={() => props.onEdit(row)}>
                                                                    <i className="ti ti-pencil" aria-hidden="true" />
                                                                </button>
                                                            )}
                                                            <button type="button" className="btn btn-sm btn-ghost-secondary" aria-label={`Удалить: ${title}, ${day(row.date)}`} onClick={() => props.onDelete(row)}>
                                                                <i className="ti ti-trash" aria-hidden="true" />
                                                            </button>
                                                        </td>
                                                    )}
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>
                    {page.total > page.limit && (
                        <div className="card card-body mt-3">
                            <Pagination page={page.page} perPage={page.limit} total={page.total} hrefFor={props.hrefForPage} onPage={props.setPage} />
                        </div>
                    )}
                </div>
            )}
        </>
    );
}
