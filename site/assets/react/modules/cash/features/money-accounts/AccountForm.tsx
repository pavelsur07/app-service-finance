import { useEffect, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { FieldError } from '@/react/shared/ui/FieldError';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import { details, decimal, errors, labels, payload } from './accounts';
import type { Draft, Field } from './accounts';
import { save } from './accounts.api';
import type { Account, Props } from './accounts.api';

interface FormProps extends Props {
    account: Account | null;
    today: string;
    onClose: () => void;
    onSaved: () => void;
}
const icons: Record<string, string> = { bank: 'building-bank', cash: 'cash', ewallet: 'wallet', crypto_wallet: 'currency-bitcoin' };
export function AccountForm({ account, today, onClose, onSaved, types, currencies, csrfToken }: FormProps): JSX.Element {
    const [draft, set] = useState<Draft>(
        account
            ? { ...account, minimum_safe_balance: account.minimum_safe_balance === '0.00' ? '' : account.minimum_safe_balance }
            : {
                  name: '',
                  currency: 'RUB',
                  type: 'bank',
                  is_default: false,
                  opening_balance: '',
                  minimum_safe_balance: '',
                  opening_balance_date: today,
              },
    );
    const [fields, setFields] = useState<Readonly<Record<string, string>>>({});
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const form = useRef<HTMLFormElement>(null);
    const request = useRef<AbortController | null>(null);
    useEffect(() => () => request.current?.abort(), []);
    useEffect(() => {
        form.current?.querySelector<HTMLElement>('[aria-invalid=true]')?.focus();
    }, [fields, busy]);
    async function submit(): Promise<void> {
        if (request.current) return;
        const invalid = errors(draft, account);
        setFields(invalid);
        setError('');
        if (Object.keys(invalid).length) return;
        const controller = new AbortController();
        request.current = controller;
        setBusy(true);
        try {
            await save(account?.id ?? null, payload(draft, account), csrfToken, controller.signal);
            onSaved();
        } catch (e) {
            setError(errorText(e));
            if (e instanceof ApiError) setFields(e.fields ?? {});
        } finally {
            request.current = null;
            setBusy(false);
        }
    }
    const input = (k: Field): JSX.Element => {
        const date = k === 'opening_balance_date';
        const money = k === 'opening_balance' || k === 'minimum_safe_balance';
        return (
            <div key={k} className="mb-3">
                <label className="form-label" htmlFor={k}>
                    {labels[k]}
                    {money ? ', ' + draft.currency : ''}
                </label>
                <input
                    id={k}
                    type={date ? 'date' : 'text'}
                    className={'form-control' + (fields[k] ? ' is-invalid' : '')}
                    required={date || k === 'name'}
                    max={date ? today : undefined}
                    inputMode={money ? 'decimal' : undefined}
                    data-autofocus={k === 'name' ? true : undefined}
                    value={draft[k] ?? ''}
                    aria-invalid={Boolean(fields[k])}
                    aria-describedby={fields[k] ? k + '-error' : undefined}
                    onChange={(e) => set({ ...draft, [k]: e.target.value })}
                    placeholder={
                        k === 'minimum_safe_balance'
                            ? 'Без ограничения'
                            : money
                              ? '0,00'
                              : k === 'account_number' || k === 'corr_account'
                                ? '20 цифр'
                                : k === 'bic'
                                  ? '9 цифр'
                                  : undefined
                    }
                />
                {fields[k] && <FieldError id={k + '-error'}>{fields[k]}</FieldError>}
                {k === 'account_number' && <small className="form-hint">По номеру сопоставляем выписки из банка.</small>}
            </div>
        );
    };
    return (
        <Modal
            title={account ? 'Изменить счёт' : 'Новый счёт'}
            onClose={onClose}
            busy={busy}
            scrollable
            footer={
                <>
                    <button className="btn" disabled={busy} onClick={onClose}>
                        Отмена
                    </button>
                    <button type="submit" form="money-form" className="btn btn-primary" disabled={busy}>
                        {busy ? 'Сохраняем…' : account ? 'Сохранить' : 'Добавить счёт'}
                    </button>
                </>
            }
        >
            <form
                noValidate
                id="money-form"
                ref={form}
                onSubmit={(e) => {
                    e.preventDefault();
                    void submit();
                }}
            >
                <fieldset disabled={busy} className="border-0 p-0 m-0">
                    <legend className="form-label">Тип</legend>
                    <div className="vf-cx-types">
                        {Object.entries(types).map(([type, title]) => (
                            <button
                                type="button"
                                key={type}
                                className={draft.type === type ? 'active' : ''}
                                aria-pressed={draft.type === type}
                                onClick={() => set({ ...draft, type })}
                            >
                                <i className={'ti ti-' + icons[type]} aria-hidden="true" />
                                {title}
                            </button>
                        ))}
                    </div>
                    {input('name')}
                    {details(draft.type, Boolean(account?.iban)).map((k) =>
                        k === 'bic' ? (
                            <div className="vf-cx-2" key={k}>
                                {input('bic')}
                                {input('bank_name')}
                            </div>
                        ) : k === 'bank_name' ? null : (
                            input(k)
                        ),
                    )}
                    <div className="vf-cx-2">
                        <div className="mb-3">
                            <label htmlFor="currency" className="form-label">
                                Валюта
                            </label>
                            <select
                                id="currency"
                                className="form-select"
                                value={draft.currency}
                                disabled={account !== null && !account.can_change_currency}
                                onChange={(e) => set({ ...draft, currency: e.target.value })}
                            >
                                {[...new Set([...currencies, draft.currency])].map((c) => (
                                    <option key={c}>{c}</option>
                                ))}
                            </select>
                            <small className="form-hint">После сохранения валюту изменить нельзя.</small>
                        </div>
                        {input('minimum_safe_balance')}
                        {input('opening_balance')}
                        {input('opening_balance_date')}
                    </div>
                    {account &&
                        (decimal(draft.opening_balance) !== account.opening_balance ||
                            draft.opening_balance_date !== account.opening_balance_date) && (
                            <p className="alert alert-warning">
                                Остатки пересчитаются с указанной даты. Операции до неё в остаток не войдут.
                            </p>
                        )}
                    <label className="form-check">
                        <input
                            className="form-check-input"
                            type="checkbox"
                            checked={draft.is_default}
                            onChange={(e) => set({ ...draft, is_default: e.target.checked })}
                        />
                        Основной счёт для новых операций
                    </label>
                    <small className="form-hint">У компании может быть только один основной счёт.</small>
                </fieldset>
                {error && (
                    <div role="alert" className="alert alert-danger mt-2">
                        {error}
                    </div>
                )}
            </form>
        </Modal>
    );
}
