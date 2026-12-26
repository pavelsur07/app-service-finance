import { useState } from 'react';
import { Amount } from '@/react/shared/ui/Amount';
import type { DealCard } from './dealCard.types';
import type { FinancialCard } from './financial';
import { amountRemainder, lineRemainder } from './financial';

function LineInput({ id, name, qty, amount }: { id: string; name: string; qty: string; amount: string }): JSX.Element {
    const [mode, setMode] = useState('lineAmounts');
    return <div className="col-12 col-lg-6">
        <div className="fw-semibold text-break">{name}</div>
        <div className="text-secondary mb-1">Осталось {qty} · <Amount value={amount} currency="₽" /></div>
        <div className="input-group">
            <select className="form-select" aria-label={'Способ реализации · ' + name} value={mode} onChange={e => setMode(e.target.value)}>
                <option value="lineAmounts">С НДС, ₽</option>
                <option value="quantities">Количество</option>
            </select>
            <input key={mode} className="form-control" inputMode="decimal" name={mode + '.' + id} aria-label={'В акт · ' + name} placeholder="Пропустить" />
        </div>
    </div>;
}

export function SaleFields({ card, data }: { card: DealCard; data: FinancialCard }): JSX.Element {
    const history = data.sales.flatMap(sale => !sale.cancelled_at && sale.breakdown ? [sale.breakdown] : []);
    const expenses = [
        ...card.charges.map(c => ({ id: c.id, name: c.charge_type, amount: c.cost ?? c.amount, kind: 'charges' as const })),
        ...data.allocations.filter(a => !a.detached_at).map(a => ({ id: a.id, name: 'ОПиУ · ' + a.category + ' № ' + (a.number ?? '—'), amount: a.amount, kind: 'sources' as const })),
    ];
    return <>
        <div className="col-12"><h3>Позиции акта</h3>Заполните только реализованные позиции. Для закрытия дробного остатка укажите всю оставшуюся сумму.</div>
        {card.items.map(item => {
            const left = lineRemainder(item, history.map(sale => sale.lines));
            return left.amount !== '0.00' && <LineInput key={item.id} id={item.id} name={item.name} {...left} />;
        })}
        {expenses.length > 0 && <div className="col-12">
            <h3>Как распределить расходы</h3>
            <p>По умолчанию расходы делятся по доле выручки без НДС. Можно выбрать позицию или указать сумму вручную. Ноль оставит расход для следующего акта.</p>
            {expenses.map(row => {
                const parts = history.map(sale => sale[row.kind][row.id]).filter(Boolean);
                const linked = parts.map(part => part.item).find(Boolean);
                const left = amountRemainder(row.amount, parts.map(part => part.amount));
                if (left === '0.00') return null;
                return <div key={row.id} className="row g-2 align-items-center mb-2">
                    <div className="col-12 col-md-4 text-break">{row.name} · Осталось <Amount value={left} currency="₽" /></div>
                    <div className="col-12 col-md-4">
                        <select name={'costItems.' + row.id} aria-label={'Позиция расхода · ' + row.name} className="form-select" defaultValue={linked ?? ''} disabled={Boolean(linked) || left !== row.amount}>
                            <option value="">Общий расход</option>
                            {card.items.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
                        </select>
                    </div>
                    <div className="col-12 col-md-4">
                        <input className="form-control" inputMode="decimal" name={'costAmounts.' + row.id} aria-label={'Затраты в акте · ' + row.name} placeholder="Автоматически, ₽" disabled={Boolean(linked)} />
                    </div>
                </div>;
            })}
        </div>}
    </>;
}
