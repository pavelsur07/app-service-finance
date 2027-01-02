import { useState } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { cn } from '@/react/shared/lib/cn';
import { formatMinor } from '../common/money';
import { AccountCell } from '../common/AccountCell';
import { AccountHint } from './AccountHint';
import { PAGES } from './cash.api';
import type { ActiveRule, CashAccount, CashGroup, Money, Scope } from './cash.types';
import type { Choice } from './reviewModel';
import { affectedAmount, chosenAccount, effectText, number, operationsText, replaceText, scopeHint, scopeLabel, scopeOf, scopesOf, selectedOf } from './reviewModel';

export interface ReviewGroupProps {
    onReload: () => void;
    group: CashGroup;
    accounts: readonly CashAccount[];
    rules: readonly ActiveRule[];
    money: Money;
    choice: Choice;
    saving: boolean;
    disabled: boolean;
    onChoice: (choice: Choice) => void;
    onAssign: (account: CashAccount, scope: Scope, sourceIds: string[]) => void;
}

/** Группа «Разбора»: счёт, охват и раскрытый список операций. */
export function ReviewGroup({ onReload, group, accounts, rules, money, choice, saving, disabled, onChoice, onAssign }: ReviewGroupProps): JSX.Element {
    const [open, setOpen] = useState(false);
    const account = accounts.find(({ id }) => id === chosenAccount(group, choice)) ?? null;
    const scope = scopeOf(group, choice, account);
    const selected = selectedOf(group, choice);
    const sign = group.inflow ? '+' : '−';
    const party = group.party ?? 'Без контрагента';
    const label = `${group.category ?? 'Без статьи'}, ${party}`;
    const closed = (scope === 'operation' ? selected : group.operations).filter((operation) => operation.closed).length;
    const ids = (scope === 'operation' ? selected : group.operations).map(({ id }) => id);
    const replaced = replaceText(group, scope, account, rules, accounts, money);
    const pick = (accountId: string): void => onChoice({ ...choice, accountId });

    return (
        <>
            <tr>
                <td>
                    <div className="vf-bk-pay">
                        <button type="button" className="vf-cat-toggle" aria-expanded={open} aria-label={`Операции: ${label}`} onClick={() => setOpen(!open)}>
                            <i className={cn('ti ti-chevron-right vf-cat-chev', open && 'is-open')} aria-hidden="true" />
                        </button>
                        <div>
                            <div className="vf-bk-t">{group.inflow ? 'Поступление' : 'Расход'} · {group.category ?? 'Без статьи'}</div>
                            <div className="vf-bk-s">{party} · {operationsText(group.count)}</div>
                        </div>
                    </div>
                </td>
                <td className="vf-bk-c-sum">{sign}{formatMinor(BigInt(group.amount), money.digits)}</td>
                <td className="vf-bk-c-acc">
                    <AccountCell accounts={accounts} account={account} recommended={group.options} label={label} create={{ href: PAGES.newAccount, onOpen: () => window.addEventListener('focus', onReload, { once: true }) }} onSelect={pick} />
                    <AccountHint row={group} account={account} accounts={accounts} onPick={pick} />
                    {account !== null && ids.length > 0 && <span className="vf-bk-hint">{effectText(group.inflow, account, affectedAmount(group, scope, choice), money)}</span>}
                    {closed > 0 && <span className="vf-bk-hint is-bad">В закрытом месяце: {number(closed)}. Проведём после открытия периода</span>}
                </td>
                <td className="vf-bk-c-for">
                    <select className="form-select" aria-label={`Для чего действует: ${label}`} value={scope} onChange={(event) => onChoice({ ...choice, scope: event.target.value as Scope })}>
                        {scopesOf(group, account).map((item) => <option key={item} value={item}>{scopeLabel(group, item, selected.length)}</option>)}
                    </select>
                    <span className="vf-bk-hint">{scopeHint(group, scope, account, money)}</span>
                    {replaced !== null && <span className="vf-bk-hint is-bad">{replaced}</span>}
                    {group.categoryId === null && group.operations[0] !== undefined && <span className="vf-bk-hint">Чтобы создать правило, <a href={PAGES.transaction(group.operations[0].id)}>укажите статью в ДДС</a></span>}
                </td>
                <td className="vf-bk-c-go">
                    <button type="button" className="btn btn-primary" disabled={disabled || account === null || ids.length === 0} onClick={() => account !== null && onAssign(account, scope, ids)}>{saving ? 'Сохраняю…' : 'Назначить'}</button>
                </td>
            </tr>
            {open && (
                <tr className="vf-bk-ops">
                    <td colSpan={5}>
                        {group.operations.map((operation) => (
                            <label key={operation.id} className="vf-bk-op">
                                <input
                                    type="checkbox"
                                    className="form-check-input"
                                    checked={scope !== 'operation' || selected.includes(operation)}
                                    disabled={scope !== 'operation' || group.operations.length === 1}
                                    aria-label={`Включить операцию ${formatDateRu(operation.date)}, ${operation.description || operation.account}`}
                                    onChange={() => onChoice({ ...choice, off: selected.includes(operation) ? [...(choice.off ?? []), operation.id] : (choice.off ?? []).filter((id) => id !== operation.id) })}
                                />
                                <span>{formatDateRu(operation.date)}</span>
                                <span>{[operation.description, operation.account].filter((text) => text !== '').join(' · ')}{operation.closed && <span className="vf-bk-s is-bad"> Период закрыт</span>}</span>
                                <span className="vf-bk-op__s">{sign}{formatMinor(BigInt(operation.amount), money.digits)}</span>
                            </label>
                        ))}
                        {group.count > group.operations.length && <div className="vf-bk-s">Показаны последние {number(group.operations.length)}, ещё {number(group.count - group.operations.length)}</div>}
                    </td>
                </tr>
            )}
        </>
    );
}
