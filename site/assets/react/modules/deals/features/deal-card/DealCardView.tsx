import type { ReactNode, Ref } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { navClick } from '@/react/shared/lib/navClick';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { STATUS_CLASS } from '../common/status';
import { optionLabel } from '../deals-list/filters';
import { abilities, formatQty, reducesAmount } from './card';
import type { Tab } from './card';
import { CHARGE_TYPES, DEALS_INDEX, dealHref, editHref } from '../common/dealRoutes.api';
import type { DealCard, DealCardPageProps, Dialog } from './dealCard.types';

export interface DealCardViewProps {
    page: DealCardPageProps;
    card: DealCard;
    /** Карточка перечитывается. */
    busy: boolean;
    notice: string | null;
    onNoticeClose: () => void;
    tab: Tab;
    tabHref: (tab: Tab) => string;
    onTab: (tab: Tab) => void;
    onOpen: (dialog: Dialog) => void;
    panelRef: Ref<HTMLDivElement>;
}

/** Карточка сделки, только пропсы. */
export function DealCardView(props: DealCardViewProps): JSX.Element {
    const { page, card, tab, onOpen } = props;
    const can = abilities(card.status, page.canWrite);
    const tabs: { id: Tab; label: string; count: number }[] = [
        { id: 'items', label: 'Позиции', count: card.items.length },
        { id: 'charges', label: 'Прямые расходы', count: card.charges.length },
        { id: 'adjustments', label: 'Корректировки', count: card.adjustments.length },
    ];
    const add: Record<Tab, { allowed: boolean; label: string; dialog: Dialog }> = {
        items: { allowed: can.edit, label: 'Добавить позицию', dialog: { kind: 'item', item: null } },
        charges: { allowed: can.edit, label: 'Добавить расход', dialog: { kind: 'charge' } },
        adjustments: { allowed: can.edit, label: 'Добавить корректировку', dialog: { kind: 'adjustment' } },
    };

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Сделки</li>
                            <li className="breadcrumb-item"><a href={DEALS_INDEX}>Реестр сделок</a></li>
                            <li className="breadcrumb-item active" aria-current="page">{card.number}</li>
                        </ol>
                    </nav>
                    <h1>
                        Сделка {card.number}{' '}
                        <span className={`badge vf-status align-middle ${STATUS_CLASS[card.status]}`}>{optionLabel(page.statuses, card.status)}</span>
                    </h1>
                    {card.title !== null && <p className="vf-ops-head__lead text-break">{card.title}</p>}
                </div>
                {can.open && (
                    <div className="btn-list d-print-none">
                        <button type="button" className="btn btn-ghost-danger" onClick={() => onOpen({ kind: 'cancel' })}>Отменить сделку</button>
                        {card.status === 'confirmed' && page.canFinanceRead && <a className="btn" href={dealHref(card.id) + '?section=contract'}>Условия договора</a>}
                        {can.edit && <a className="btn" href={editHref(card.id)}><i className="ti ti-pencil me-1" aria-hidden="true" />Изменить</a>}
                        {can.edit && <button type="button" className="btn btn-primary" onClick={() => onOpen({ kind: 'confirm' })}>Подтвердить</button>}
                    </div>
                )}
            </div>

            {props.notice !== null && (
                <div className="alert alert-success alert-dismissible mb-3" role="status">
                    <span>{props.notice}</span>
                    <button type="button" className="btn-close" aria-label="Закрыть" onClick={props.onNoticeClose} />
                </div>
            )}

            <div className={cn('card mb-3', props.busy && 'opacity-50')} aria-busy={props.busy}>
                <div className="card-body">
                    <dl className="row g-3 mb-0">
                        <Fact label="Сумма"><Amount value={card.total_amount} currency="₽" /></Fact>
                        <Fact label="Ручные расходы"><Amount value={card.total_direct_cost} currency="₽" /></Fact>
                        <Fact label="Сумма сделки минус ручные расходы"><Amount value={card.margin} currency="₽" /></Fact>
                        <Fact label="Дата в шапке">{formatDateRu(card.recognized_at)}</Fact>
                        <Fact label="Тип сделки">{optionLabel(page.types, card.type)}</Fact>
                        <Fact label="Канал">{optionLabel(page.channels, card.channel)}</Fact>
                        <Fact label="Контрагент">{card.counterparty?.name ?? '—'}</Fact>
                    </dl>
                </div>
            </div>

            <div className="card cashflow-ops vf-ops mb-4">
                <div className="card-header">
                    <ul className="nav nav-tabs card-header-tabs">
                        {tabs.map(({ id, label, count }) => (
                            <li className="nav-item" key={id}>
                                <a className={cn('nav-link', id === tab && 'active')} href={props.tabHref(id)} aria-current={id === tab ? 'page' : undefined} onClick={navClick(() => props.onTab(id))}>
                                    {label} <span className="cnt">{count}</span>
                                </a>
                            </li>
                        ))}
                    </ul>
                </div>
                <div
                    ref={props.panelRef}
                    tabIndex={-1}
                    role="region"
                    aria-label={tabs.find(({ id }) => id === tab)?.label}
                    className={props.busy ? 'opacity-50' : undefined}
                    style={{ outline: 'none' }}
                >
                    {(add[tab].allowed || tab === 'charges') && (
                        <div className="p-3 d-flex align-items-center gap-3 d-print-none">
                            {add[tab].allowed && (
                                <button type="button" className="btn btn-sm" onClick={() => onOpen(add[tab].dialog)}>
                                    <i className="ti ti-plus me-1" aria-hidden="true" />{add[tab].label}
                                </button>
                            )}
                            {tab === 'charges' && <a href={CHARGE_TYPES}>Типы расходов</a>}
                        </div>
                    )}
                    {tab === 'items' && <Items card={card} page={page} editable={can.edit} onOpen={onOpen} />}
                    {tab === 'charges' && <Charges card={card} editable={can.edit} onOpen={onOpen} />}
                    {tab === 'adjustments' && <Adjustments card={card} page={page} />}
                </div>
            </div>
        </>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }): JSX.Element {
    return (
        <div className="col-6 col-md-4 col-xl-3">
            <dt className="text-secondary fw-normal">{label}</dt>
            <dd className="mb-0 text-break">{children}</dd>
        </div>
    );
}

function Table({ empty, count, head, children }: { empty: string; count: number; head: ReactNode; children: ReactNode }): JSX.Element {
    if (count === 0) {
        return <div className="vf-ops-empty"><div className="vf-ops-empty__title">{empty}</div></div>;
    }

    return (
        <div className="table-responsive">
            <table className="table card-table table-vcenter vf-ops-table">
                <thead><tr>{head}</tr></thead>
                <tbody>{children}</tbody>
            </table>
        </div>
    );
}

interface RowsProps {
    card: DealCard;
    onOpen: (dialog: Dialog) => void;
    editable: boolean;
}

const ACTIONS = <th className="w-1"><span className="visually-hidden">Действия</span></th>;

function Items({ card, page, editable, onOpen }: RowsProps & { page: DealCardPageProps }): JSX.Element {
    return (
        <Table
            empty="Позиций пока нет"
            count={card.items.length}
            head={<><th>Наименование</th><th>Вид</th><th className="text-end">Количество</th><th className="text-end">{editable ? 'Цена' : 'Исходная цена'}, ₽</th><th className="text-end">Без НДС, ₽</th><th className="text-end">НДС, ₽</th><th className="text-end">Затраты по плану, ₽</th><th className="text-end">Итого, ₽</th>{editable && ACTIONS}</>}
        >
            {card.items.map((item) => (
                <tr key={item.id}>
                    <td className="text-break">{item.name}</td>
                    <td>{optionLabel(page.itemKinds, item.kind)}</td>
                    <td className="text-end text-nowrap">{formatQty(item.qty)}{item.unit !== null && ` ${item.unit}`}</td>
                    <td className="text-end text-nowrap"><Amount value={item.price} /></td>
                    <td className="text-end text-nowrap">{item.netAmount ? <Amount value={item.netAmount} /> : '—'}</td>
                    <td className="text-end text-nowrap">
                        {item.vatMode === 'exempt' ? 'Без НДС' : item.vatAmount ? <><Amount value={item.vatAmount} /><div className="text-secondary small">{item.vatRate}% {item.vatMode === 'extra' ? 'сверху' : 'в цене'}</div></> : '—'}
                    </td>
                    <td className="text-end text-nowrap">{item.plannedCost ? <Amount value={item.plannedCost} /> : '—'}</td>
                    <td className="text-end text-nowrap"><Amount value={item.amount} /></td>
                    {editable && (
                        <td className="text-end">
                            <RowMenu
                                name={item.name}
                                actions={[
                                    { icon: 'ti-pencil', label: 'Изменить', run: () => onOpen({ kind: 'item', item }) },
                                    { icon: 'ti-trash', label: 'Удалить', run: () => onOpen({ kind: 'remove-item', item }) },
                                ]}
                            />
                        </td>
                    )}
                </tr>
            ))}
        </Table>
    );
}

function Charges({ card, editable, onOpen }: RowsProps): JSX.Element {
    return (
        <Table
            empty="Прямых расходов пока нет"
            count={card.charges.length}
            head={<><th>Тип расходов</th><th className="text-nowrap">Дата признания</th><th>Комментарий</th><th className="text-end">Сумма, ₽</th>{editable && ACTIONS}</>}
        >
            {card.charges.map((charge) => (
                <tr key={charge.id}>
                    <td className="text-break">{charge.charge_type}</td>
                    <td className="text-nowrap">{formatDateRu(charge.recognized_at)}</td>
                    <td className="text-break">{charge.comment ?? '—'}</td>
                    <td className="text-end text-nowrap"><Amount value={charge.amount} /><div className="text-secondary">В затратах <Amount value={charge.cost ?? charge.amount} /></div></td>
                    {editable && (
                        <td className="text-end">
                            <RowMenu name={charge.charge_type} actions={[{ icon: 'ti-trash', label: 'Удалить', run: () => onOpen({ kind: 'remove-charge', charge }) }]} />
                        </td>
                    )}
                </tr>
            ))}
        </Table>
    );
}

function Adjustments({ card, page }: { card: DealCard; page: DealCardPageProps }): JSX.Element {
    return (
        <Table
            empty="Корректировок пока нет"
            count={card.adjustments.length}
            head={<><th>Тип</th><th className="text-nowrap">Дата признания</th><th>Комментарий</th><th className="text-end">Сумма, ₽</th></>}
        >
            {card.adjustments.map((adjustment) => (
                <tr key={adjustment.id}>
                    <td>{optionLabel(page.adjustmentTypes, adjustment.type)}</td>
                    <td className="text-nowrap">{formatDateRu(adjustment.recognized_at)}</td>
                    <td className="text-break">{adjustment.comment ?? '—'}</td>
                    <td className="text-end text-nowrap"><Amount value={adjustment.amount} negate={reducesAmount(adjustment.type)} /></td>
                </tr>
            ))}
        </Table>
    );
}

function RowMenu({ name, actions }: { name: string; actions: { icon: string; label: string; run: () => void }[] }): JSX.Element {
    return (
        <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn btn-ghost-secondary btn-icon vf-ops-icon" ariaLabel={`Действия: ${name}`}>
            {(close) => actions.map(({ icon, label, run }) => (
                <button key={label} type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); run(); }}>
                    <i className={`ti ${icon} me-2`} aria-hidden="true" />{label}
                </button>
            ))}
        </DropdownMenu>
    );
}
