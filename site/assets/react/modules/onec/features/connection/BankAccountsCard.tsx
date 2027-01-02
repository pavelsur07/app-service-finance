import { ReferenceCell } from '@/react/shared/reference-picker';
import { useEffect, useId, useState } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import type { BankAccount, MoneyAccount, Pending } from './connection.types';
import { currentChoice, linkOptions, overlapText, startHint, suggestedStart } from './format';

export interface BankAccountsCardProps {
    items: readonly BankAccount[];
    moneyAccounts: readonly MoneyAccount[];
    canWrite: boolean;
    busy: boolean;
    pending: Pending | null;
    onLink: (account: BankAccount, moneyAccountId: string | null, importFrom: string | null) => void;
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
    const savedFrom = item.import_from ?? '';
    const hintId = useId();
    const [choice, setChoice] = useState(linked);
    const [fromChoice, setFromChoice] = useState(savedFrom);
    // Новая привязка в карточке сбрасывает выбор.
    useEffect(() => {
        setChoice(linked);
        setFromChoice(savedFrom);
    }, [linked, savedFrom]);
    const options = linkOptions(item, moneyAccounts);
    const selected = currentChoice(choice, linked, options);

    // Выбранный счёт пропал из списка — дата тоже возвращается к сохранённой.
    const from = selected === choice ? fromChoice : savedFrom;
    const changed = selected !== linked || (selected !== '' && from !== savedFrom);
    const moneyAccount = moneyAccounts.find(({ id }) => id === selected);
    const overlap = changed ? overlapText(from, moneyAccount) : null;

    const account = options.find(({ id }) => id === selected);
    const title = account && [account.label, account.hint].filter(Boolean).join(' · ');

    if (!canWrite) {
        return linked === '' ? null : <div className="text-secondary mt-1">Денежный счёт: {title}{savedFrom !== '' && `, загрузка с ${formatDateRu(savedFrom)}`}</div>;
    }
    if (!item.present && linked === '') {
        return null;
    }

    return (
        <form
            className="d-flex flex-wrap align-items-center gap-2 mt-2"
            onSubmit={(event) => {
                event.preventDefault();
                if (busy || !changed) {
                    return;
                }
                // Кнопка после сохранения исчезнет — фокус остаётся в строке.
                event.currentTarget.querySelector<HTMLButtonElement>('button[type=button]')?.focus();
                onLink(item, selected === '' ? null : selected, selected === '' || from === '' ? null : from);
            }}
        >
            <div className="vf-reference-field">
                <ReferenceCell
                    label={title}
                    items={options}
                    buttonProps={{ 'aria-label': `Денежный счёт для ${item.number}`, 'aria-disabled': saving }}
                    value={selected}
                    placeholder="Без привязки"
                    allLabel="Без привязки"
                    onChange={(id) => {
                        if (saving) {
                            return;
                        }
                        setChoice(id);
                        setFromChoice(id === linked ? savedFrom : suggestedStart(moneyAccounts.find((candidate) => candidate.id === id)));
                    }}
                />
            </div>
            {selected !== '' && (
                <label className="d-flex align-items-center gap-2 text-nowrap">
                    Загружать с
                    <input
                        type="date"
                        className="form-control"
                        value={from}
                        required={changed && moneyAccount?.last_operation_date != null}
                        readOnly={saving || !item.present || moneyAccount === undefined}
                        aria-describedby={hintId}
                        onChange={(event) => setFromChoice(event.target.value)}
                    />
                </label>
            )}
            {(changed || saving) && (
                <button type="submit" className="btn btn-primary" aria-disabled={busy}>{saving ? 'Сохраняю…' : 'Сохранить'}</button>
            )}
            {selected !== '' && (
                <div id={hintId} className={`w-100 small ${overlap === null ? 'text-secondary' : 'text-warning'}`}>
                    {overlap ?? startHint(from, moneyAccount)}
                </div>
            )}
        </form>
    );
}
