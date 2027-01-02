import { useContext, useState } from 'react';
import { DealPair } from '../common/DealPair';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { amendmentBody, excessAdvance, lineRemainder } from './financial';
import type { Choice, FinancialCard } from './financial';
import { Action, Field, Money, Metrics, ProjectError } from './FinancialAction';
import type { FinancialPanelProps as Props } from './FinancialPanel';

const contractFields = [
    ['plannedDate', 'planned_date', 'Плановая дата выполнения'],
    ['managerId', 'manager_id', 'Ответственный'],
    ['projectId', 'project_id', 'Проект'],
    ['centerId', 'center_id', 'ЦФО'],
    ['paymentTerms', 'payment_terms', 'Условия оплаты'],
    ['comment', 'comment', 'Комментарий'],
] as const;

function ContractPair({data,draft}: {data:FinancialCard; draft:boolean}): JSX.Element | null {
    const [value,setValue] = useState({projectId:data.terms?.project_id ?? '', centerId:data.terms?.center_id ?? ''});
    const error = useContext(ProjectError);
    return data.choices ? <DealPair {...data.choices}
        errors={{projectId: error && <small className="text-danger" role="alert">{error}</small>}} value={value} onChange={setValue} prefix={draft ? '' : 'changes.'} /> : null;
}

export function Contract({ card, data, canEdit, save }: Omit<Props, 'preview'> & { data: FinancialCard }): JSX.Element {
    const { terms: t, summary: s, choices, amendments } = data;
    const draft = card.status === 'draft';
    const options: Record<string, Choice[] | undefined> = {
        managerId: choices?.members.map(m => ({ id: m.id, name: m.label })),
        projectId: choices?.projects,
        centerId: choices && Array.from(new Map(choices.pairs.map(p => [p.responsibilityCenterId, { id: p.responsibilityCenterId, name: p.responsibilityCenterName }])).values()),
    };
    const display = (key: string, value?: string | null) => !value ? '—' : key === 'plannedDate'
        ? formatDateRu(value) : options[key]?.find(o => o.id === value)?.name ?? value;
    const fields = contractFields.map(([key, column, label]) => {
        if (key === 'projectId') return <ContractPair key={'pair-' + (t?.version ?? 0)} data={data} draft={draft} />;
        if (key === 'centerId') return null;
        const value = t?.[column];
        if (key === 'paymentTerms' || key === 'comment') return <label key={key} className="col-12 col-md-6">
            <span className="form-label">{label}</span>
            <textarea className="form-control" rows={3} name={(draft ? '' : 'changes.') + key} defaultValue={value ?? ''} />
        </label>;
        const list = options[key];
        const missing = list && value && !list.some(o => o.id === value);
        return <Field key={key} label={label} dictionary={key === 'managerId' ? 'members' : undefined} name={(draft ? '' : 'changes.') + key} date={key === 'plannedDate'}
            value={value} options={missing ? [...list, { id: value, name: 'Вне справочника', disabled: true }] : list} optional />;
    });
    const version = t?.version ?? 0;
    if (draft && canEdit && choices) return <Action path="/terms" label="Сохранить условия" save={save} extra={{ version }}>
        <Field label="Номер договора" name="contractNumber" value={t?.contract_number} optional />
        <Field label="Дата договора" name="contractDate" date value={t?.contract_date} optional />
        {fields}
    </Action>;
    const active = data.sales.filter(row => !row.cancelled_at);
    const lines = active.flatMap(row => row.breakdown ? [row.breakdown.lines] : []);
    const items = active.length !== lines.length || card.adjustments.length || s.unrealized === '0.00' ? []
        : card.items.filter(item => item.vatAmount != null).map(item => ({ ...item, left: lineRemainder(item, lines).amount })).filter(item => item.left !== '0.00');
    const remaining = Object.fromEntries(items.map(item => [item.id, item.left]));
    const previous = Object.fromEntries(contractFields.map(([key, column]) => [key, t?.[column] ?? null]));
    const excess = excessAdvance(s);
    return <div className="text-break">
        <h3>Договор № {t?.contract_number ?? '—'} {t?.contract_date && 'от ' + formatDateRu(t.contract_date)}</h3>
        <Metrics entries={[['Стоимость с НДС', s.gross], ['Не выполнено', s.unrealized], ['Аванс', s.advance]]} />
        <dl className="row">{contractFields.map(([key, column, label]) => <div key={key} className="col-12 col-md-4">
            <dt className="text-secondary fw-normal">{label}</dt><dd>{display(key, t?.[column]).split(/\r?\n/).map((line, i) => <span key={i}>{i > 0 && <br />}{line}</span>)}</dd>
        </div>)}</dl>
        {excess !== '0.00' && <p className="alert alert-warning">Оплачено сверх договора на <Money value={excess} />. Аванс сохранён. Оформите возврат отдельно на вкладке «Деньги».</p>}
        {amendments.length > 0 && data.schedule.some(row => row.calendar && !['CANCELED','PAID'].includes(row.calendar.status)) &&
            <p className="alert alert-warning">Проверьте график платежей. Допсоглашения не меняют плановые платежи автоматически.</p>}
        {canEdit && choices && card.status === 'confirmed' && <details key={version} className="border rounded p-3 mb-3">
            <summary className="fw-semibold">Новое допсоглашение</summary>
            <p className="mt-2">Условия действуют с даты подписания. Акты, оплаты и график сохранятся. Стоимость подписанного акта меняется на вкладке «Признание».</p>
            <Action path="/amendments" label="Провести подписанное соглашение" extra={{ version }} save={save}
                serialize={values => amendmentBody(values, previous, remaining)}>
                <Field name="number" label="Номер допсоглашения" />
                <Field name="signedAt" label="Дата подписания" date />
                <Field name="reason" label="Причина изменения" />
                {fields}
                {items.length > 0 && <div className="col-12"><h4>Стоимость невыполненной части с НДС</h4>
                    Укажите новую сумму остатка только для изменённых позиций. Количество и ставка НДС сохранятся.</div>}
                {items.map(item => <label key={item.id} className="col-12 col-md-6">
                    <span className="form-label">{item.name} · остаток <Money value={item.left} /></span>
                    <input className="form-control" inputMode="decimal" placeholder="Новая сумма, ₽" name={'remainingAmounts.' + item.id} />
                </label>)}
            </Action>
        </details>}
        {amendments.length > 0 && <h3>История допсоглашений</h3>}
        {amendments.map(({ id, number, signed_at, reason, previous: before, current, version: revision }) => (
            <article key={id} className="border-top py-2">
                <h4>№ {number} от {formatDateRu(signed_at)} · версия {revision}{revision > version && ' · позже выбранной даты'}</h4>
                <p>{reason}</p>
                {contractFields.map(([key, column, label]) => {
                    const old = before.terms?.[column] ?? null;
                    const next = current.terms?.[column] ?? null;
                    return old !== next && <div key={key}>{label} · {display(key, old)} → {display(key, next)}</div>;
                })}
                {card.items.map(item => {
                    const old = before.items[item.id], next = current.items[item.id];
                    return old && next && old.gross !== next.gross && <div key={item.id}>{item.name} · <Money value={old.gross} /> → <Money value={next.gross} /> · НДС <Money value={old.vat} /> → <Money value={next.vat} /></div>;
                })}
                {before.gross !== current.gross && <strong>Всего по договору · <Money value={before.gross} /> → <Money value={current.gross} /></strong>}
            </article>
        ))}
    </div>;
}
