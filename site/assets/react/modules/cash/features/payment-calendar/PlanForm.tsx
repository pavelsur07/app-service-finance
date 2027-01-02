import { DirectoryReference } from '@/react/shared/reference-picker/References';
import { treeItems } from '@/react/shared/reference-picker/sources';
import { ReferenceField } from '@/react/shared/reference-picker';
import { useState } from 'react';
import { treeFromFlat } from '@/dds_tree_rows.js';

import { creationKey } from '@/react/shared/lib/creationKey';
import type { Direction, Panel } from './calendar';
import { equivalent, money, unit } from './calendar';
import { batch } from './changes';
import type { Command } from './changes';
import type { Actions } from './Panels';
import { Consequence } from './Consequence';

interface FormProps extends Actions {
    panel: Extract<Panel, { kind: 'form' }>;
}
export function PlanForm({ panel, props, data, accounts, open, save, busy }: FormProps): JSX.Element {
    const { plan, preset } = panel;
    const [key] = useState(creationKey);
    const [type, setType] = useState<Direction>(preset.type ?? 'OUTFLOW');
    const [date, setDate] = useState(preset.date ?? data.today);
    const [amount, setAmount] = useState(plan?.amount.replace('.', ',') ?? '');
    const initialCurrency = preset.currency ?? (data.currency === 'ALL' ? 'RUB' : data.currency);
    const fiat = ['RUB', 'USD', 'EUR', 'KZT'];
    const [account, setAccount] = useState(
        preset.account ??
            (accounts.length === 1
                ? accounts[0]
                : !fiat.includes(initialCurrency)
                  ? (Object.keys(data.accounts).find((id) => data.accountCurrencies[id] === initialCurrency) ?? '')
                  : ''),
    );
    const [freeCurrency, setFreeCurrency] = useState(initialCurrency);
    const [confirmed, confirm] = useState(false);
    const currency = data.accountCurrencies[account] ?? freeCurrency;
    const [enteredIn, setEnteredIn] = useState(initialCurrency);
    const changed = plan ? plan.currency !== currency : !!amount && enteredIn !== currency;
    const rate = data.rates[currency];
    const [category, setCategory] = useState(preset.category ?? '');
    const [party, setParty] = useState({ id: plan?.counterparty ?? '', label: plan?.party ?? '' });
    const [comment, setComment] = useState(plan?.comment ?? '');
    const [frozen, setFrozen] = useState(plan?.frozen ?? false);
    // У поступления фиксацию не ставят, но поставленную раньше можно снять.
    const freezable = type === 'OUTFLOW' || !!plan?.frozen;
    const [following, setFollowing] = useState(false);
    const [repeat, setRepeat] = useState('');
    const [until, setUntil] = useState('');
    const normalized = amount.replace(/\s/g, '').replace(',', '.');
    const valid = /^\d{1,12}(\.\d{1,2})?$/.test(normalized) && Number(normalized) > 0;
    const rub = valid ? equivalent(normalized, rate?.rate ?? null) : null;
    const ready =
        (!(changed || following) || confirmed) &&
        valid &&
        category &&
        date &&
        (date === plan?.date || date >= data.today) &&
        (!repeat || until > date);
    const command: Command = {
        ...(plan ? batch('edit', [plan]) : { action: 'create', key }),
        type,
        date,
        amount: normalized,
        currency,
        confirmCurrency: confirmed,
        account: account || null,
        category,
        counterparty: party.id || null,
        comment,
        ...(freezable ? { frozen } : {}),
        following,
        ...(repeat ? { repeat, until } : {}),
    };
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                if (ready && !busy) save(command);
            }}
        >
            <div className="offcanvas-body">
                <div className="btn-group w-100 mb-3 vf-cal-seg">
                    {(['OUTFLOW', 'INFLOW'] as const).map((t) => (
                        <button
                            type="button"
                            className={'btn ' + (type === t ? 'active' : '')}
                            key={t}
                            onClick={() => {
                                if (type !== t) {
                                    setType(t);
                                    setCategory('');
                                }
                            }}
                        >
                            {t === 'OUTFLOW' ? 'Платёж' : 'Поступление'}
                        </button>
                    ))}
                </div>
                <div className="mb-3">
                    <span className="form-label">Контрагент</span>
                    <DirectoryReference
                        value={party.id}
                        valueLabel={party.label}
                        placeholder="Без контрагента"
                        onParty={(item) => setParty(item ?? { id: '', label: '' })}
                    />
                </div>
                <div className="vf-cal-pair mb-3">
                    <label className="form-label">
                        Сумма, {unit(currency)}
                        <input
                            className="form-control"
                            inputMode="decimal"
                            value={amount}
                            onChange={(e) => {
                                setAmount(e.target.value);
                                setEnteredIn(currency);
                                confirm(false);
                            }}
                            required
                        />
                        {currency !== 'RUB' && valid && (
                            <small className="form-hint">
                                {rub ? '≈ ' + money(rub) + ' · ЦБ РФ на ' + rate.date : 'Нет курса ЦБ для оценки в ₽'}
                            </small>
                        )}
                        {amount && !valid && (
                            <span className="vf-cal-err">
                                Введите положительную сумму до двух знаков после запятой.
                            </span>
                        )}
                    </label>
                    <label className="form-label">
                        Дата
                        <input
                            className="form-control"
                            type="date"
                            disabled={plan?.frozen}
                            min={date === plan?.date ? undefined : data.today}
                            value={date}
                            onChange={(e) => setDate(e.target.value)}
                            required
                        />
                    </label>
                </div>
                <div className="mb-3">
                    <span className="form-label">Статья</span>
                    <ReferenceField
                        tree
                        dictionary="dds"
                        items={treeItems(
                            treeFromFlat(props.categories),
                            false,
                            (x) => x.flow === 'both' || x.flow === (type === 'INFLOW' ? 'in' : 'out'),
                        )}
                        value={category}
                        placeholder="Выберите статью"
                        onChange={setCategory}
                    />
                </div>
                <label className="form-label mb-3">
                    Счёт
                    <ReferenceField
                        dictionary="accounts"
                        items={Object.entries(data.accounts).map(([id, name]) => ({
                            id,
                            name,
                            hint: data.accountCurrencies[id],
                        }))}
                        value={account}
                        onChange={(id) => {
                            setAccount(id);
                            setFreeCurrency(fiat.includes(currency) ? currency : 'RUB');
                            confirm(false);
                        }}
                        placeholder="Любой счёт"
                        allLabel="Любой счёт"
                    />
                </label>
                {!account && (
                    <label className="form-label mb-3">
                        Валюта
                        <select
                            className="form-select"
                            value={currency}
                            onChange={(e) => {
                                setFreeCurrency(e.target.value);
                                confirm(false);
                            }}
                        >
                            {fiat.map((code) => (
                                <option key={code}>{code}</option>
                            ))}
                        </select>
                    </label>
                )}
                {(changed || following) && (
                    <label className="form-check">
                        <input
                            type="checkbox"
                            className="form-check-input"
                            checked={confirmed}
                            disabled={!valid}
                            onChange={(e) => confirm(e.target.checked)}
                        />
                        Подтверждаю сумму {valid ? money(normalized, currency) : unit(currency)}
                        {following
                            ? ' для этого и всех следующих неоплаченных платежей серии, включая платежи в других валютах'
                            : ' вместо ' + (plan ? money(plan.amount, plan.currency) : unit(enteredIn))}
                        . Автоматического пересчёта нет.
                    </label>
                )}
                {!plan && (
                    <div className="vf-cal-pair mb-3">
                        <label className="form-label">
                            Повтор
                            <select className="form-select" value={repeat} onChange={(e) => setRepeat(e.target.value)}>
                                <option value="">Не повторять</option>
                                <option value="WEEKLY">Каждую неделю</option>
                                <option value="MONTHLY">Каждый месяц</option>
                            </select>
                        </label>
                        {repeat && (
                            <label className="form-label">
                                Повторять до
                                <input
                                    className="form-control"
                                    type="date"
                                    required
                                    min={date}
                                    max={Number(date.slice(0, 4)) + 2 + date.slice(4)}
                                    value={until}
                                    onChange={(e) => setUntil(e.target.value)}
                                />
                            </label>
                        )}
                    </div>
                )}
                {plan?.series && (
                    <label className="form-label mb-3">
                        Изменить
                        <select
                            className="form-select"
                            value={following ? 'all' : 'one'}
                            onChange={(e) => {
                                setFollowing(e.target.value === 'all');
                                confirm(false);
                            }}
                        >
                            <option value="one">Только этот</option>
                            <option value="all">Этот и следующие</option>
                        </select>
                    </label>
                )}
                <label className="form-label mb-3">
                    Комментарий
                    <input
                        className="form-control"
                        value={comment}
                        onChange={(e) => setComment(e.target.value)}
                        placeholder="Необязательно"
                    />
                </label>
                {freezable && (
                    <label className="form-check">
                        <input
                            className="form-check-input"
                            type="checkbox"
                            checked={frozen}
                            onChange={(e) => setFrozen(e.target.checked)}
                        />
                        Зафиксировать срок
                        <span className="form-check-description">
                            Для налогов, зарплаты и других платежей, которые нельзя задержать. Их не предложим
                            переносить при разрыве.
                        </span>
                    </label>
                )}
            </div>
            <div className="vf-cal-foot is-col">
                <Consequence
                    data={data}
                    currency={data.currency === 'ALL' && rate?.rate ? 'ALL' : currency}
                    {...{ props, accounts: account && accounts.includes(account) ? accounts : [] }}
                    command={ready ? command : undefined}
                />
                <div className="vf-cal-foot__row">
                    <button type="submit" className="btn btn-primary" disabled={busy || !ready}>
                        {plan ? 'Сохранить' : 'Добавить'}
                    </button>
                    <button type="button" className="btn" disabled={busy} onClick={() => open()}>
                        Отмена
                    </button>
                </div>
            </div>
        </form>
    );
}
