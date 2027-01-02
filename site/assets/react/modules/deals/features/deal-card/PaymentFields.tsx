import { ReferenceField } from '@/react/shared/reference-picker';
import { useState } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { amountRemainder, paymentBalance } from './financial';
import type { FinancialCard } from './financial';

interface Props {
    choices: NonNullable<FinancialCard['choices']>;
    onValid: (ready: boolean) => void;
}

export function PaymentFields({ choices, onValid }: Props): JSX.Element {
    const [cash, select] = useState('');
    const [values, setValues] = useState<Record<string, string>>({});
    const receipt = choices.receipts.find(r => r.id === cash);
    const groups = new Map<string, typeof choices.paymentTargets>();
    const debts: Record<string, string> = {};
    for (const target of choices.paymentTargets) {
        const rows = groups.get(target.id) ?? [];
        rows.push(target);
        groups.set(target.id, rows);
        if (target.sale_id && target.due) debts[target.sale_id] = target.due;
    }
    const available = receipt?.available ?? '0.00';
    const balance = paymentBalance(available, values, debts);
    const input = (name: string, label: string): JSX.Element =>
        <input name={name} aria-label={label} className="form-control" inputMode="decimal" placeholder="Сумма, ₽"
            value={values[name] ?? ''} onChange={e => {
                const next = { ...values, [name]: e.target.value };
                setValues(next);
                onValid(!paymentBalance(available, next, debts).error);
            }} />;
    return <>
        <div className="col-12">
            <label htmlFor="deal-receipt" className="form-label">Поступление покупателя из ДДС</label>
            <ReferenceField
                name="cashId"
                value={cash}
                buttonProps={{ id: 'deal-receipt', 'aria-required': true, 'aria-label': 'Поступление покупателя из ДДС' }}
                placeholder="Выберите поступление"
                allLabel="Выберите поступление"
                items={choices.receipts.map((row) => ({
                    id: row.id,
                    name: formatDateRu(row.occurred_at.slice(0, 10)) + ' · ' + row.amount + ' ₽',
                    hint: 'Доступно ' + row.available + ' ₽ · ' + row.id.slice(-6),
                }))}
                onChange={(id) => {
                    if (id === cash) return;
                    select(id);
                    setValues({});
                    onValid(false);
                }}
            />
        </div>
        {receipt && <>
            <div className="col-12">Заполните только нужные строки. Свободный остаток останется у покупателя. Если деньги поступили раньше акта, НДС аванса зачтётся на дату акта.</div>
            {Array.from(groups, ([id, rows]) => <div key={id} className="col-12">
                <div className="border rounded p-3">
                    <h3 className="mb-2 text-break">{rows[0].number} {rows[0].title}</h3>
                    {rows.map(row => row.sale_id && row.due && row.recognized_at && <label key={row.sale_id} className="row g-2 align-items-center mb-2">
                        <span className="col-12 col-md-8 text-break">Документ № {row.sale_number} от {formatDateRu(row.recognized_at)} · Долг <Amount value={row.due} currency="₽" /></span>
                        <span className="col-12 col-md-4">{input('saleAmounts.' + row.sale_id, 'В счёт документа ' + row.sale_number + ' · ' + row.number)}</span>
                    </label>)}
                    <label className="row g-2 align-items-center">
                        <span className="col-12 col-md-8">Аванс на будущие реализации</span>
                        <span className="col-12 col-md-4">{input('advances.' + id, 'Аванс · ' + rows[0].number)}</span>
                    </label>
                </div>
            </div>)}
            <div className="col-12" aria-live="polite">
                <div className="bg-light rounded p-3 d-flex flex-wrap gap-3">
                    <span>Доступно <Amount value={available} currency="₽" /></span>
                    <span>Назначено <Amount value={balance.total} currency="₽" /></span>
                    <strong>Остаток <Amount value={balance.left} currency="₽" /></strong>
                </div>
                {balance.error && <div className="mt-2 text-secondary">{balance.error}</div>}
            </div>
        </>}
    </>;
}

export function PaymentShares({ shares }: { shares: FinancialCard['payments'][number]['shares'] }): JSX.Element {
    return <details className="mt-2">
        <summary>Назначения по всем сделкам покупателя</summary>
        {shares.map(row => {
            const advance = amountRemainder(row.amount, [row.unallocated, ...row.offsets.map(o => o.amount)]);
            return row.amount !== '0.00' && <div className="mt-2" key={row.id}>
                <strong>{row.number} · <Amount value={row.amount} currency="₽" /></strong>
                {row.offsets.map((o, index) => <div key={index}>Документ № {o.number} · <Amount value={o.amount} currency="₽" /></div>)}
                {advance !== '0.00' && <div>Аванс · <Amount value={advance} currency="₽" /></div>}
                {row.unallocated !== '0.00' && <div>Ожидает распределения · <Amount value={row.unallocated} currency="₽" /></div>}
            </div>;
        })}
    </details>;
}
