import { useEffect, useRef, useState } from 'react';
import { isSearch, matches } from '@/react/shared/category-tree/tree';
import { cn } from '@/react/shared/lib/cn';
import { usePopover } from '@/react/shared/ui/usePopover';
import { formatShort, withSymbol } from './money';
import './account-picker.css';

/** Счёт баланса для выбора. */
export interface PickAccount {
    id: string;
    name: string;
    code: string;
    article: string;
    side: 'asset' | 'passive';
    /** Остаток сейчас, минимальные единицы. */
    balance?: string;
    archived?: boolean;
}

export interface AccountPickerProps {
    accounts: readonly PickAccount[];
    /** Выбранный счёт; null — не выбран. */
    account: PickAccount | null;
    /** Подпись, когда счёт не выбран. */
    placeholder?: string;
    /** Счета других строк: повторить счёт нельзя. */
    taken?: ReadonlySet<string>;
    /** Счета, которые стоят первыми под заголовком «Подходят по шаблону». */
    recommended?: readonly string[];
    /** Действия над списком: «Создать счёт „…“ и связать». */
    actions?: readonly { label: string; run: () => void }[];
    /** «строка 2» — для экранного диктора. */
    label: string;
    invalid?: boolean;
    describedBy?: string;
    /** Остаток справа; у начальных остатков его нет. */
    balance?: { digits: number; symbol: string };
    autoOpen?: boolean;
    disabled?: boolean;
    onSelect: (id: string) => void;
    /** Ссылка «Новый счёт»: открывается в новой вкладке. */
    create?: { href: string; onOpen: () => void };
}

const FIRST_FOCUS = ['input'];
const GROUPS = [['recommended', 'Подходят по шаблону'], ['asset', 'Актив'], ['passive', 'Пассив']] as const;
const NONE: ReadonlySet<string> = new Set();

const hits = (account: PickAccount, query: string): boolean => !isSearch(query)
    || matches({ id: '', parentId: null, name: account.name, code: account.code }, query)
    || matches({ id: '', parentId: null, name: account.article, code: null }, query);

/** Выбор счёта: поиск по названию, статье и коду, группы по сторонам. Архивные не предлагаются. */
export function AccountPicker({ accounts, account, placeholder = 'Выберите счёт', taken = NONE, recommended = [], actions = [], label, invalid = false, describedBy, balance, create, autoOpen = false, disabled = false, onSelect }: AccountPickerProps): JSX.Element {
    const { open, toggle, close, rootRef, buttonRef } = usePopover(FIRST_FOCUS);
    const [query, setQuery] = useState('');
    const opened = useRef(false);
    useEffect(() => {
        if (autoOpen && !opened.current) {
            opened.current = true;
            toggle();
        }
    }, [autoOpen, toggle]);

    const found = open ? accounts.filter((item) => item.archived !== true && hits(item, query)) : [];
    const pick = (id: string): void => {
        onSelect(id);
        setQuery('');
        close();
    };
    const name = account === null ? placeholder : `${account.name}${account.archived === true ? ' — в архиве' : ''}`;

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
                disabled={disabled}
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
                        {actions.map((action) => (
                            <button key={action.label} type="button" className="dropdown-item" onClick={() => { close(); action.run(); }}>
                                <i className="ti ti-plus me-2" aria-hidden="true" />{action.label}
                            </button>
                        ))}
                        {GROUPS.map(([group, title]) => {
                            const options = found.filter((item) => (recommended.includes(item.id) ? 'recommended' : item.side) === group);

                            return options.length > 0 && (
                                <div key={group} role="group" aria-label={title}>
                                    <div className="vf-bd-group">{title}</div>
                                    {options.map((item) => (
                                        <button key={item.id} type="button" className="dropdown-item" disabled={taken.has(item.id)} aria-current={item.id === account?.id ? 'true' : undefined} onClick={() => pick(item.id)}>
                                            <span className="vf-bd-opt">
                                                <span>{item.name}<small>{item.article} · {item.code}</small></span>
                                                <span className="vf-bd-opt__r">{taken.has(item.id) ? 'уже в документе' : balance !== undefined && item.balance !== undefined && withSymbol(formatShort(BigInt(item.balance), balance.digits), balance.symbol)}</span>
                                            </span>
                                        </button>
                                    ))}
                                </div>
                            );
                        })}
                        {found.length === 0 && <div className="vf-ops-pop__empty" role="status">{isSearch(query) ? `Счёт «${query.trim()}» не найден.` : 'Подходящих счетов нет.'}</div>}
                    </div>
                    {create !== undefined && (
                        <div className="vf-bd-pop__foot">
                            <a href={create.href} target="_blank" rel="noopener" onClick={create.onOpen}><i className="ti ti-plus me-1" aria-hidden="true" />Новый счёт</a>
                            <span>откроется в новой вкладке</span>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
