import { useEffect, useRef, useState } from 'react';
import type { BankAccount, MoneyAccount, Pending } from './connection.types';
import { currentChoice, linkOptions } from './format';

export interface BankAccountsCardProps {
    items: readonly BankAccount[];
    moneyAccounts: readonly MoneyAccount[];
    canWrite: boolean;
    busy: boolean;
    pending: Pending | null;
    onLink: (account: BankAccount, moneyAccountId: string | null) => void;
}

export function BankAccountsCard({ items, moneyAccounts, canWrite, busy, pending, onLink }: BankAccountsCardProps): JSX.Element {
    return (
        <section className="card vf-ops mb-3" aria-labelledby="onec-banks">
            <div className="card-header"><h2 className="card-title" id="onec-banks">Банковские счета</h2></div>
            {items.length === 0 ? (
                <div className="card-body text-secondary">1С ещё не передала банковские счета.</div>
            ) : (
                <div className="list-group list-group-flush">
                    {items.map((item) => (
                        <div key={item.id} className="list-group-item">
                            <div>
                                <strong>{item.number}</strong> · {item.bank_name} · {item.currency}
                                {!item.present && <>{' '}<span className="badge bg-secondary-lt">Нет в 1С</span></>}
                                {item.money_account_id === null && <>{' '}<span className="badge bg-yellow-lt">Не привязан, выписка не загружается</span></>}
                            </div>
                            <Link
                                item={item}
                                moneyAccounts={moneyAccounts}
                                canWrite={canWrite}
                                busy={busy}
                                saving={pending?.kind === 'link' && pending.id === item.id}
                                onLink={onLink}
                            />
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}

interface LinkProps extends Omit<BankAccountsCardProps, 'items' | 'pending'> {
    item: BankAccount;
    saving: boolean;
}

function Link({ item, moneyAccounts, canWrite, busy, saving, onLink }: LinkProps): JSX.Element | null {
    const linked = item.money_account_id ?? '';
    const [choice, setChoice] = useState(linked);
    const selectRef = useRef<HTMLSelectElement>(null);
    // Новая привязка в карточке сбрасывает выбор.
    useEffect(() => setChoice(linked), [linked]);
    const options = linkOptions(item, moneyAccounts);
    const selected = currentChoice(choice, linked, options);

    if (!canWrite) {
        return linked === '' ? null : <div className="text-secondary mt-1">Денежный счёт: {options.find(({ id }) => id === linked)?.label}</div>;
    }
    if (!item.present && linked === '') {
        return null;
    }

    return (
        <form
            className="d-flex flex-wrap gap-2 mt-2"
            onSubmit={(event) => {
                event.preventDefault();
                if (busy) {
                    return;
                }
                // Кнопка после сохранения исчезнет — фокус остаётся в строке.
                selectRef.current?.focus();
                onLink(item, selected === '' ? null : selected);
            }}
        >
            <select
                ref={selectRef}
                className="form-select w-auto mw-100"
                aria-label={`Денежный счёт для ${item.number}`}
                value={selected}
                aria-disabled={saving}
                onChange={(event) => !saving && setChoice(event.target.value)}
            >
                <option value="">Без привязки</option>
                {options.map(({ id, label }) => <option key={id} value={id}>{label}</option>)}
            </select>
            {(selected !== linked || saving) && (
                <button type="submit" className="btn btn-primary" aria-disabled={busy}>{saving ? 'Сохраняю…' : 'Сохранить'}</button>
            )}
        </form>
    );
}
