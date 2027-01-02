import { Amount } from '@/react/shared/ui/Amount';
import { EmptyState } from '@/react/shared/ui/EmptyState';
import { Pagination } from '@/react/shared/ui/Pagination';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { currencySymbol } from '@/react/shared/format/amount';
import type { UrlState } from '@/react/shared/lib/useUrlState';
import type { Account, Accounts } from './accounts.api';
import type { Filter } from './accounts';
interface ViewProps {
    data: Accounts;
    url: UrlState<Filter>;
    types: Record<string, string>;
    canWrite: boolean;
    onEdit: (id: string) => void;
    onStatus: (account: Account) => void;
}
export function AccountsView({ data, url, types, canWrite, onEdit, onStatus }: ViewProps): JSX.Element {
    const { state, navigate, hrefFor } = url;
    const { q, closed, limit } = state;
    const visible = data.accounts.filter(
        (a) => a.closed === closed && [a.name, a.account_number, a.bank_name].join(' ').toLowerCase().includes(q.trim().toLowerCase()),
    );
    const page = Math.min(state.page, Math.max(1, Math.ceil(visible.length / limit)));
    if (!data.accounts.length)
        return (
            <div className="card">
                <EmptyState title="Счетов пока нет" hint="Добавьте расчётный счёт или кассу, чтобы вносить операции и видеть остатки.">
                    {canWrite && (
                        <button className="btn btn-primary" onClick={() => onEdit('new')}>
                            Добавить счёт
                        </button>
                    )}
                </EmptyState>
            </div>
        );
    return (
        <div className="card cashflow-ops vf-ops">
            <div className="vf-cx-bar">
                <div className="vf-seg vf-dl-tabs" role="group" aria-label="Какие счета показать">
                    {[false, true].map((value) => (
                        <button
                            type="button"
                            className={value === closed ? 'active' : ''}
                            key={String(value)}
                            aria-pressed={value === closed}
                            onClick={() => navigate({ ...state, page: 1, closed: value })}
                        >
                            {value ? 'Закрытые' : 'Действующие'}{' '}
                            <span className="ms-1 badge bg-secondary-lt">{data.accounts.filter((a) => a.closed === value).length}</span>
                        </button>
                    ))}
                </div>
                <input
                    className="form-control vf-ops-search"
                    type="search"
                    aria-label="Поиск счетов"
                    placeholder="Название, номер или банк"
                    value={q}
                    onChange={(e) => navigate({ ...state, q: e.target.value, page: 1 }, true)}
                />
                <span className="is-end">
                    {Object.entries(data.totals).map(([currency, value]) => (
                        <span className="ms-2" key={currency}>
                            Всего <Amount value={value} currency={currencySymbol(currency)} />
                        </span>
                    ))}
                </span>
            </div>
            {visible.length === 0 ? (
                <EmptyState title={q ? 'Ничего не нашлось' : closed ? 'Нет закрытых счетов' : 'Нет действующих счетов'}>
                    {q && (
                        <button className="btn" onClick={() => navigate({ ...state, page: 1, q: '' })}>
                            Сбросить поиск
                        </button>
                    )}
                </EmptyState>
            ) : (
                <>
                    <table className="table card-table vf-cx-t">
                        <thead>
                            <tr>
                                <th>Счёт</th>
                                <th>Тип</th>
                                <th className="n">Остаток сегодня</th>
                                <th className="n vf-cx-hide">Не ниже</th>
                                {canWrite && (
                                    <th className="vf-cx-actions">
                                        <span className="visually-hidden">Действия</span>
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody>
                            {visible.slice((page - 1) * limit, page * limit).map((a) => {
                                const money = (value: string): JSX.Element => (
                                    <Amount value={value} currency={currencySymbol(a.currency)} />
                                );
                                const sub =
                                    a.type === 'bank'
                                        ? [a.bank_name, a.account_number ? '••' + a.account_number.slice(-4) : null]
                                        : a.type === 'cash'
                                          ? [a.location, a.responsible_person]
                                          : [a.provider, a.wallet_id];
                                return (
                                    <tr key={a.id}>
                                        <td>
                                            {canWrite && !closed ? (
                                                <button
                                                    type="button"
                                                    className="btn btn-link p-0 b text-start"
                                                    onClick={() => onEdit(a.id)}
                                                >
                                                    {a.name}
                                                </button>
                                            ) : (
                                                <b>{a.name}</b>
                                            )}{' '}
                                            {a.is_default && <span className="badge bg-blue-lt">Основной</span>}
                                            <div className="vf-cx-s">{sub.filter(Boolean).join(' · ') || a.currency}</div>
                                        </td>
                                        <td className="w">
                                            {types[a.type]}
                                            {a.type === 'bank' && !closed && (
                                                <div className="vf-cx-s">{a.bank_connected ? 'Подключён к банку' : 'Загрузка выписок'}</div>
                                            )}
                                        </td>
                                        <td className="n w">
                                            <span className="vf-cx-m">Остаток сегодня </span>
                                            {money(a.balance)}
                                            {a.below_minimum && <div className="vf-cx-s vf-cx-warn">ниже минимума</div>}
                                            {a.minimum_safe_balance !== '0.00' && (
                                                <div className="vf-cx-s d-xl-none">Не ниже {money(a.minimum_safe_balance)}</div>
                                            )}
                                        </td>
                                        <td className="n vf-cx-hide">
                                            {a.minimum_safe_balance === '0.00' ? '—' : money(a.minimum_safe_balance)}
                                        </td>
                                        {canWrite && (
                                            <td className="c x">
                                                {closed ? (
                                                    <button className="btn btn-sm" onClick={() => onStatus(a)}>
                                                        Открыть снова
                                                    </button>
                                                ) : (
                                                    <DropdownMenu
                                                        buttonClassName="btn btn-icon btn-ghost-secondary"
                                                        ariaLabel={'Действия — ' + a.name}
                                                        label="⋯"
                                                    >
                                                        {(close) => (
                                                            <>
                                                                <button
                                                                    className="dropdown-item"
                                                                    role="menuitem"
                                                                    onClick={() => {
                                                                        close();
                                                                        onEdit(a.id);
                                                                    }}
                                                                >
                                                                    Изменить
                                                                </button>
                                                                <button
                                                                    role="menuitem"
                                                                    className="dropdown-item text-danger"
                                                                    onClick={() => {
                                                                        close();
                                                                        onStatus(a);
                                                                    }}
                                                                >
                                                                    Закрыть счёт
                                                                </button>
                                                            </>
                                                        )}
                                                    </DropdownMenu>
                                                )}
                                            </td>
                                        )}
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                    {visible.length > limit && (
                        <Pagination
                            page={page}
                            perPage={limit}
                            total={visible.length}
                            hrefFor={(p) => hrefFor({ ...state, page: p })}
                            onPage={(p) => navigate({ ...state, page: p })}
                        />
                    )}
                </>
            )}
        </div>
    );
}
