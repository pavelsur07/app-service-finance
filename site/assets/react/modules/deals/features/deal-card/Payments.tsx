import { useState } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import type { Body } from './dealCard.api';
import { units } from './financial';
import { PaymentFields, PaymentShares } from './PaymentFields';
import type { FinancialCard } from './financial';
import { Action, Field, Money, Currency } from './FinancialAction';
import type { FinancialPanelProps as Props } from './FinancialPanel';

interface PaymentsProps {
    data: FinancialCard;
    save: Props['save'];
    canWrite: boolean;
}

export function Payments({ data, save, canWrite }: PaymentsProps): JSX.Element {
    const [ready, setReady] = useState(false);
    const choices = canWrite ? data.choices : undefined;
    const displayed = new Set<string>();
    return <>
        {!data.payments.length && <p>Нет привязанных поступлений.</p>}
        {data.payments.map(p => {
            const active = !p.detached_at && p.gross !== '0.00';
            const first = active && !displayed.has(p.cash_id);
            if (first) displayed.add(p.cash_id);
            const version = p.distribution_version;
            return <div key={p.id} className="mb-3 text-break border-bottom pb-3">
                <div className="fw-semibold">ДДС от {formatDateRu(p.paid_at)} · {p.cash_id.slice(-6)} · В сделке <Money value={p.gross} /></div>
                {p.assigned_at !== p.paid_at && <p className="text-warning mb-1">Распределено во взаиморасчётах {formatDateRu(p.assigned_at)} после освобождения денег</p>}
                {p.reassigned !== '0.00' && <div>Переназначено <Money value={p.reassigned} /></div>}
                {p.advance_vat !== '0.00' && <div>НДС с аванса <Money value={p.advance_vat} /></div>}
                {active && p.unallocated !== '0.00' && <p className="text-warning">Ожидает распределения <Money value={p.unallocated} /></p>}
                {p.detached_at && <p>Связь снята. {p.detach_reason}</p>}
                {first && <PaymentShares shares={p.shares} />}
                {active && p.available && p.available !== '0.00' && <Refund available={p.available} choices={choices} extra={{ paymentId: p.id }} save={save} />}
                {first && p.protected && <p className="text-secondary">Возврат или корректировка закрепили распределение этого платежа.</p>}
                {first && choices && !p.protected && <details className="mt-2">
                    <summary>{version ? 'Отменить распределение целиком' : 'Отвязать платёж'}</summary>
                    {version && <p className="mt-2">Все зачёты и авансы этого поступления по всем сделкам будут отменены. Деньги останутся у покупателя в нераспределённых поступлениях. ДДС сохранится.</p>}
                    <Action path="/payments/detach" label={version ? 'Подтвердить отмену всех назначений' : 'Снять связь и сохранить платёж в ДДС'} save={save} extra={{ paymentId: p.id, distributionVersion: version }}>
                        <Field label="Причина" name="reason" />
                    </Action>
                </details>}
            </div>;
        })}
        {data.corrections.filter(c => c.available !== '0.00').map(c => <div key={c.id} className="mb-3 text-break">
            <strong>Корректировка № {c.number} от {formatDateRu(c.signed_at)}</strong>
            <Refund available={c.available} choices={choices} extra={{ correctionId: c.id }} save={save} />
        </div>)}
        {data.refunds.length > 0 && <section className="mb-3">
            <h3>Возвраты покупателю</h3>
            {data.refunds.map(r => <div className="mb-2 text-break" key={r.id}>
                {formatDateRu(r.paid_at)} · ДДС {r.cash_id.slice(-6)} · <Money value={r.gross} /> · {r.reason}
                <div className="text-secondary">{r.payment_id
                    ? <>Аванс по поступлению {data.payments.find(p => p.id === r.payment_id)?.cash_id.slice(-6)} · Сторно НДС <Money value={r.vat} /></>
                    : <>Переплата по корректировке № {data.corrections.find(c => c.id === r.correction_id)?.number}</>}</div>
            </div>)}
        </section>}
        {choices && (choices.receipts.length === 0 ? <p>Нет доступных поступлений покупателя.</p> :
            <Action path="/payments" label="Распределить платёж" save={save} disabled={!ready}>
                <PaymentFields choices={choices} onValid={setReady} />
                <Currency />
            </Action>)}
    </>;
}

interface RefundProps {
    available: string;
    choices: FinancialCard['choices'];
    extra: Body;
    save: Props['save'];
}

function Refund({ available, choices, extra, save }: RefundProps): JSX.Element {
    const payments = choices?.outflows.filter(o => units(o.amount, 2) <= units(available, 2)) ?? [];
    return <div className="mt-2">
        {extra.paymentId ? 'Свободный аванс' : 'К возврату покупателю'} · <Money value={available} />
        {choices && <details className="mt-1">
            <summary>{extra.paymentId ? 'Вернуть аванс' : 'Вернуть переплату'}</summary>
            <p className="mt-2">Вся выплата будет связана с этим основанием. {extra.paymentId ? 'НДС аванса будет сторнирован на дату выплаты.' : 'Выручка и НДС уже изменены корректировкой.'}</p>
            {payments.length === 0 ? <p>Нет доступной выплаты в пределах остатка. Проверьте сумму и покупателя в ДДС.</p> :
                <Action path="/refunds" label="Подтвердить возврат" save={save} extra={extra}>
                    <Field name="cashId" dictionary="payments" label="Выплата из ДДС" options={payments.map(o => ({
                        id: o.id, name: formatDateRu(o.occurred_at) + ' · ' + o.amount + ' ₽ · ' + o.id.slice(-6),
                    }))} />
                    <Field name="reason" label="Причина возврата" />
                </Action>}
        </details>}
    </div>;
}
