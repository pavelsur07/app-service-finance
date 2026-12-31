import { useEffect, useRef, useState } from 'react';
import { isSearch, matches } from '@/react/shared/category-tree/tree';
import { cn } from '@/react/shared/lib/cn';
import { usePopover } from '@/react/shared/ui/usePopover';
import { formatShort, withSymbol } from '../common/money';
import { PAGES } from './document.api';
import type { DocAccount } from './document.types';

export interface AccountPickerProps {
    accounts: readonly DocAccount[];
    /** Выбранный счёт; null — не выбран. */
    account: DocAccount | null;
    /** Счета других строк: повторить счёт нельзя. */
    taken: ReadonlySet<string>;
    /** «строка 2» — для экранного диктора. */
    label: string;
    invalid: boolean;
    describedBy?: string;
    /** Остаток справа; у начальных остатков его нет. */
    balance: { digits: number; symbol: string } | null;
    canCreate: boolean;
    autoOpen: boolean;
    onSelect: (id: string) => void;
    /** Пользователь ушёл создавать счёт в новую вкладку. */
    onCreate: () => void;
}

const FIRST_FOCUS = ['input'];
const SIDES = [['asset', 'Актив'], ['passive', 'Пассив']] as const;

const hits = (account: DocAccount, query: string): boolean => !isSearch(query)
    || matches({ id: '', parentId: null, name: account.name, code: account.code }, query)
    || matches({ id: '', parentId: null, name: account.article, code: null }, query);

/** Выбор счёта: поиск по названию, статье и коду, группы по сторонам. Архивные не предлагаются. */
export function AccountPicker({ accounts, account, taken, label, invalid, describedBy, balance, canCreate, autoOpen, onSelect, onCreate }: AccountPickerProps): JSX.Element {
    const { open, toggle, close, rootRef, buttonRef } = usePopover(FIRST_FOCUS);
    const [query, setQuery] = useState('');
    const opened = useRef(false);
    useEffect(() => {
        if (autoOpen && !opened.current) {
            opened.current = true;
            toggle();
        }
    }, [autoOpen, toggle]);

    const found = open ? accounts.filter((item) => !item.archived && hits(item, query)) : [];
    const pick = (id: string): void => {
        onSelect(id);
        setQuery('');
        close();
    };
    const name = account === null ? 'Выберите счёт' : `${account.name}${account.archived ? ' — в архиве' : ''}`;

    return (
        <div className="dropdown vf-bd-pick" ref={rootRef}>
            <button
                ref={buttonRef}
                type="button"
                className={cn('form-select vf-df-picker', account === null && 'is-none', invalid && 'is-invalid')}
                aria-label={`Счёт, ${label}: ${name}`}
                aria-haspopup="dialog"
                aria-expanded={open}
                aria-describedby={describedBy}
                onClick={() => { setQuery(''); toggle(); }}
            >
                <span className="vf-df-party__name">{name}</span>
            </button>
            {open && (
                <div className="dropdown-menu show vf-ops-pop vf-bd-pop" role="dialog" aria-label="Выбор счёта">
                    <div className="vf-ops-pop__search">
                        <i className="ti ti-search" aria-hidden="true" />
                        <input
                            type="search"
                            className="form-control"
                            placeholder="Счёт, статья или код"
                            aria-label="Найти счёт"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            onKeyDown={(event) => {
                                if (event.key !== 'Enter') {
                                    return;
                                }
                                // Enter не отправляет форму; единственный найденный счёт — выбирает.
                                event.preventDefault();
                                const free = found.filter((item) => !taken.has(item.id));
                                if (free.length === 1 && free[0] !== undefined) {
                                    pick(free[0].id);
                                }
                            }}
                        />
                    </div>
                    <div className="vf-ops-pop__list">
                        {SIDES.map(([side, title]) => {
                            const options = found.filter((item) => item.side === side);

                            return options.length > 0 && (
                                <div key={side} role="group" aria-label={title}>
                                    <div className="vf-bd-group">{title}</div>
                                    {options.map((item) => (
                                        <button key={item.id} type="button" className="dropdown-item" disabled={taken.has(item.id)} aria-current={item.id === account?.id ? 'true' : undefined} onClick={() => pick(item.id)}>
                                            <span className="vf-bd-opt">
                                                <span>{item.name}<small>{item.article} · {item.code}</small></span>
                                                <span className="vf-bd-opt__r">{taken.has(item.id) ? 'уже в документе' : balance !== null && withSymbol(formatShort(BigInt(item.balance), balance.digits), balance.symbol)}</span>
                                            </span>
                                        </button>
                                    ))}
                                </div>
                            );
                        })}
                        {found.length === 0 && <div className="vf-ops-pop__empty" role="status">{isSearch(query) ? `Счёт «${query.trim()}» не найден.` : 'Счетов пока нет.'}</div>}
                    </div>
                    {canCreate && (
                        <div className="vf-bd-pop__foot">
                            <a href={PAGES.newAccount} target="_blank" rel="noopener" onClick={onCreate}><i className="ti ti-plus me-1" aria-hidden="true" />Новый счёт</a>
                            <span>откроется в новой вкладке</span>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
