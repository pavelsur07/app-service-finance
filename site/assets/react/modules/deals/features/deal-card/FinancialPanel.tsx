import { useEffect, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { ApiError } from '@/api/client';
import { creationKey } from '@/react/shared/lib/creationKey';
import { useResource } from '@/react/shared/lib/useResource';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { cardUrl } from './dealCard.api';
import type { Body } from './dealCard.api';
import type { DealCard } from './dealCard.types';
import { amendmentBody, excessAdvance, lineRemainder, decimal, units, costRecognition, financialBody, reviewNotes, reversalDates } from './financial';
import { PaymentFields, PaymentShares } from './PaymentFields';
import { SaleFields } from './SaleFields';
import type { Breakdown, Choice, CostPage, ExpenseLine, FinancialCard } from './financial';

interface Props {
    card: DealCard;
    canEdit: boolean;
    preview: (body: Body) => Promise<Breakdown>;
    save: (path: string, body: Body) => Promise<void>;
}

const sections = ['Экономика', 'Себестоимость', 'Договор', 'Признание', 'Деньги', 'НДС', 'График'];
const kinds: Record<string, string> = { act: 'Акт', upd: 'УПД', invoice: 'Накладная', other: 'Другой документ' };
const states: Record<string, string> = { PAID: 'Оплачен', CANCELED: 'Отменён', PLANNED: 'Запланирован', APPROVED: 'Согласован', DRAFT: 'Черновик' };

function Money({ value }: { value?: string | null }): JSX.Element {
    return value == null ? <>—</> : <Amount value={value} currency="₽" />;
}

export function Metrics({ entries }: { entries: [string, string | null][] }): JSX.Element {
    return <dl className="row g-3 mb-3">{entries.map(([label, amount]) => (
        <div className="col-6 col-md-4 col-xl-3 text-break" key={label}>
            <dt className="text-secondary fw-normal">{label}</dt>
            <dd className="fs-3 mb-0"><Money value={amount} /></dd>
        </div>
    ))}</dl>;
}

function Field({ name, label, value, options, optional, date }: {
    name: string; label: string; value?: string | null; options?: Choice[]; optional?: boolean; date?: boolean;
}): JSX.Element {
    return <label className="col-12 col-md-6 col-lg-4">
        <span className="form-label">{label}</span>
        {options ? <select className="form-select" name={name} defaultValue={value ?? ''} required={!optional}>
            <option value="">{optional ? 'Не выбрано' : 'Выберите'}</option>
            {options.map(o => <option value={o.id} key={o.id}>{o.name}</option>)}
        </select> : <input className="form-control" type={date ? 'date' : 'text'} name={name} defaultValue={value ?? ''} required={!optional} />}
    </label>;
}

function Action({ path, label, children, extra, save, preview, disabled, serialize = financialBody }: {
    serialize?: (values: FormData) => Body;
    disabled?: boolean;
    preview?: Props['preview'];
    path: string; label: string; children: ReactNode; extra?: Body; save: Props['save'];
}): JSX.Element {
    const [key] = useState(creationKey);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [calculation, setCalculation] = useState<Breakdown | null>(null);
    const sending = useRef(false);
    const submit = async (e: FormEvent<HTMLFormElement>): Promise<void> => {
        e.preventDefault();
        if (sending.current || disabled) return;
        const body = serialize(new FormData(e.currentTarget));
        if (path === '/amendments' && !body.changes && !body.remainingAmounts) {
            setError('Измените условия или стоимость остатка по позиции.');
            return;
        }
        if (path === '/corrections' && !body.lineAmounts) {
            setError('Укажите изменение стоимости хотя бы одной позиции.');
            return;
        }
        if (path === '/payments' && !body.saleAmounts && !body.advances) {
            setError('Выберите назначения платежа.');
            return;
        }
        if (path !== '/terms' && path !== '/charges/deduction' && path !== '/costs/unlink') body.requestId = key;
        sending.current = true;
        setBusy(true);
        setError('');
        try {
            if (preview && !calculation) {
                if (!body.quantities && !body.lineAmounts) {
                    setError('Укажите количество или сумму хотя бы одной позиции.');
                    return;
                }
                const result = await preview({ ...body, ...extra });
                const [whole, fraction = ''] = String(body.gross).split('.');
                if (BigInt(result.gross.replace('.', '')) !== BigInt(whole + fraction.padEnd(2, '0'))) {
                    setError('По позициям получилось ' + result.gross + ' ₽. Сверьте сумму с документом.');
                    return;
                }
                setCalculation(result);
                return;
            }
            if (calculation) {
                body.confirmedCost = calculation.manual;
                body.previewVersion = calculation.version;
            }
            await save(path, { ...body, ...extra });
        } catch (reason) {
            if (reason instanceof ApiError && reason.status === 422) setCalculation(null);
            setError(reason instanceof ApiError && reason.status !== 0
                ? Object.values(reason.fields ?? {}).join(' ') || reason.message
                : 'Нет ответа. Повторите отправку в этой форме или обновите карточку для проверки.');
        } finally {
            sending.current = false;
            setBusy(false);
        }
    };
    return <form onSubmit={submit} onChange={() => setCalculation(null)} className="mt-3">
        <fieldset disabled={busy} className="row g-3 align-items-end">{children}
            {calculation && <div className="col-12 bg-light rounded p-3" role="status">
                <h3>Проверьте суммы акта</h3>
                <Metrics entries={[['С НДС', calculation.gross], ['Выручка без НДС', calculation.net], ['Себестоимость', calculation.cost], ['Новые расходы ОПиУ', calculation.manual]]} />
                <div>Проведение подтверждает указанные суммы. Измените поля для повторного расчёта.</div>
            </div>}
            <div className="col-12"><button className="btn btn-primary" type="submit" disabled={disabled}>{busy ? 'Обработка…' : preview && !calculation ? 'Рассчитать акт' : label}</button></div>
        </fieldset>
        {error && <div role="alert" className="alert alert-danger mt-2">{error}</div>}
    </form>;
}

export function FinancialPanel({ card, canEdit, save, preview }: Props): JSX.Element {
    const [section, select] = useState(() => new URLSearchParams(window.location.search).get('section') === 'contract' ? 'Договор' : sections[0]);
    const [day, setDay] = useState('');
    const previous = useRef(card);
    const { data, error, loading, reload } = useResource<FinancialCard>(cardUrl(card.id) + '/financials' + (day ? '?asOf=' + day : ''));
    useEffect(() => {
        if (previous.current !== card) {
            previous.current = card;
            reload();
        }
    }, [card, reload]);
    return <section className="card mb-4">
        <div className="card-header flex-wrap gap-2">
            {sections.map(name => <button key={name} type="button" className={section === name ? 'btn btn-sm btn-primary' : 'btn btn-sm'} aria-pressed={section === name} onClick={() => select(name)}>{name}</button>)}
        </div>
        <div className="card-body">
            {section === 'Экономика' && <label className="form-label mb-3">Остатки и обороты с начала сделки по
                <input type="date" className="form-control mt-1" value={day} onChange={e => setDay(e.target.value)} />
                {!day && <span className="text-secondary">Сегодня</span>}
            </label>}
            {day && section !== 'Экономика' && <button className="btn mb-3" type="button" onClick={() => setDay('')}>Вернуться к текущим данным для изменений</button>}
            {loading ? <div role="status">Загрузка…</div> : error ? <div role="alert">{error} <button type="button" className="btn" onClick={reload}>Повторить</button></div>
                : data && <Details preview={preview} data={data} card={card} canEdit={canEdit && !day} save={save} section={section} />}
        </div>
    </section>;
}

function Details({ data, card, canEdit, save, section, preview }: Props & { data: FinancialCard; section: string }): JSX.Element {
    const { summary: s, terms: t } = data;
    const choices = canEdit ? data.choices : undefined;
    const confirmed = card.status === 'confirmed';
    const current = data.sales.some(sale => !sale.cancelled_at);
    const [split, setSplit] = useState(false);
    const partial = split || current;
    if (section === 'Экономика') return <>
        <Metrics entries={[
            ['Договор с НДС', s.gross], ['Получено', s.received], ['Осталось получить', s.remaining], ['Аванс', s.advance],
            ['По исходным актам', s.realized], ['Осталось реализовать', s.unrealized], ['Затраты к признанию', s.unrecognized_cost], ['Не распределено', s.unallocated],
            ['Выручка без НДС', s.revenue], ['Прямые затраты', s.cost], ['Прибыль', s.profit], ['Долг', s.debt],
            ['План выручки без НДС', s.planned_revenue], ['План затрат', s.planned], ['План прибыли', s.planned_profit], ['Просрочено', s.overdue],
        ]} />
        {data.corrections.length > 0 && <Metrics entries={[['Изменение стоимости', s.adjustment], ['С учётом корректировок', s.adjusted_realized], ['К возврату', s.refund_due]]} />}
        {s.sale && <Metrics entries={[['Затраты сверх плана (+) или экономия (−)', s.cost_variance], ['Прибыль относительно плана', s.profit_variance]]} />}
        {reviewNotes(s).map(note => <p className="text-warning" key={note}>{note}</p>)}
        <p>Исполнение договора {s.completion ?? 0}% · Рентабельность {s.marginPercent == null ? '—' : s.marginPercent + '%'} · {s.sale ? 'Есть признанная выручка' : 'Нет действующей реализации на дату'}</p>
        {s.preliminary && <p className="text-secondary">Прибыль предварительная. Проверьте расходы и входной НДС.</p>}
    </>;
    if (section === 'Себестоимость') return <>
        <Metrics entries={[
            ['Введено вручную', card.total_direct_cost], ['Распределено из ОПиУ', s.allocated_cost],
            ['Признано в сделке', s.cost], ['НДС до подтверждения вычета', s.pending_vat],
            ['Распределено по датам ОПиУ', s.source_cost], ['Ожидаемая прибыль', s.estimated_profit],
        ]} />
        <p>Расход входит в прибыль на дату признания выручки. НДС по строкам ОПиУ уточняйте в исходном документе. Повторного вычета в сделке нет.</p>
        {card.charges.length > 0 && <p className="text-warning">Проверьте, что ручные расходы не повторяют строки из ОПиУ.</p>}
        {!data.allocations.length && <p className="text-secondary">Расходы из ОПиУ ещё не распределены.</p>}
        {data.allocations.map(line => {
            const recognition = costRecognition(line.id, data.sales);
            return <article key={line.id} className="border-top py-3 text-break">
            <ExpenseTitle line={line} /> · <Money value={line.amount} />
            {line.detached_at ? <p>Распределение снято · {line.reason}</p> : <>
                {recognition.length > 0 ? <>
                    <p>В ОПиУ {formatDateRu(line.incurred_on)}</p>
                    {recognition.map(row => <p key={row.number + row.date} className={row.date !== line.incurred_on ? 'text-warning' : ''}>
                        В сделке {formatDateRu(row.date)} · № {row.number} · <Money value={row.amount} />
                    </p>)}
                    <p className="text-secondary">Для снятия распределения сначала отмените связанные акты.</p>
                </> : <p className={line.recognized_on && line.recognized_on !== line.incurred_on ? 'text-warning' : ''}>
                    В ОПиУ {formatDateRu(line.incurred_on)} · В сделке {line.recognized_on ? formatDateRu(line.recognized_on) : 'после признания выручки'}
                </p>}
                {choices && confirmed && !recognition.length && <details><summary>Снять распределение</summary>
                    <Action path="/costs/unlink" label="Снять распределение" extra={{ allocationId: line.id }} save={save}>
                        <Field name="reason" label="Причина снятия" />
                    </Action>
                </details>}
            </>}
        </article>;
        })}
        {choices && confirmed && (!current || s.unrealized !== '0.00' || data.sales.some(sale => !sale.cancelled_at && !sale.breakdown)) && <CostSources card={card} save={save} allocations={data.allocations} />}
        {choices && card.status === 'draft' && <p>Для распределения расходов подтвердите сделку.</p>}
    </>;
    if (section === 'Договор') return <Contract card={card} data={data} save={save} canEdit={canEdit} />;
    if (section === 'Признание') return <>
        {data.sales.length === 0 && <p>Реализаций пока нет. Для признания выручки подтвердите сделку и укажите подписанный документ.</p>}
        {data.sales.map(row => <article key={row.id} className="mb-3 text-break">
            <h3>{kinds[row.kind]} № {row.number} от {formatDateRu(row.signed_at)} · <Money value={row.gross} /></h3>
            <p>Признание {formatDateRu(row.recognized_at)} · НДС <Money value={row.vat} /> на {formatDateRu(row.tax_date)} · Срок оплаты {formatDateRu(row.due_date)}</p>
            {row.breakdown && <details className="mb-2"><summary>Позиции и расходы · <Money value={row.breakdown.cost} /></summary>
                {Object.entries(row.breakdown.lines).map(([id, line]) => <div key={id}>{card.items.find(i => i.id === id)?.name} · {line.qty.replace(/\.?0+$/, '')} · <Money value={line.gross} /> · НДС <Money value={line.vat} /></div>)}
                {Object.entries(row.breakdown.charges).map(([id, part]) => <div key={id}>{card.charges.find(c => c.id === id)?.charge_type} · <Money value={part.amount} /></div>)}
                {Object.entries(row.breakdown.sources).map(([id, part]) => <div key={id}>ОПиУ · {data.allocations.find(a => a.id === id)?.category} · <Money value={part.amount} /></div>)}
            </details>}
            {!row.cancelled_at && row.outstanding != null && <p>{row.applied === '0.00'
                ? row.outstanding === '0.00' ? 'Расчёты закрыты' : 'Не оплачено'
                : row.outstanding === '0.00' ? 'Оплачено' : 'Частично оплачено'} · Долг <Money value={row.outstanding} /></p>}
            {row.debtCancelledOn ? <p className="alert alert-warning">{reversalDates(row.recognized_at, row.debtCancelledOn)} {row.cancellation_reason}</p> : <>
                <a href={'/documents/' + row.finance_id}>Документ выручки</a>
                {row.cost_document_id && <a className="ms-3" href={'/documents/' + row.cost_document_id}>Документ затрат</a>}
                <Corrections card={card} sale={row} changes={data.corrections.filter(c => c.sale_id === row.id)} save={save} canWrite={Boolean(choices && confirmed)} />
                {choices && !data.amendments.some(a => a.current.protectedSales?.includes(row.id)) && !data.corrections.some(c => c.sale_id === row.id) && <details className="mt-2"><summary>Отменить проведение</summary>
                    <p>Выручка и затраты этого акта будут сняты. Аванс восстановится. Более поздняя оплата останется нераспределённой. Остальные акты сохранят свои зачёты.</p>
                    <Action path="/sales/cancel" label="Отменить проведение" extra={{ saleId: row.id }} save={save}><Field label="Причина отмены" name="reason" /></Action>
                </details>}
            </>}
        </article>)}
        {choices && confirmed && !current && <label className="form-check">
            <input type="checkbox" className="form-check-input" checked={split} onChange={event => setSplit(event.target.checked)} />
            <span className="form-check-label">Частичная реализация по позициям</span>
        </label>}
        {choices && confirmed && (!current || s.unrealized !== '0.00') && <Action key={String(partial)} preview={partial ? preview : undefined} path="/sales"  label="Признать выручку" save={save}
            serialize={values => {
                const day = String(values.get('recognizedAt'));
                let terms = t;
                for (const entry of data.amendments) {
                    if (entry.signed_at <= day) break;
                    terms = entry.previous.terms;
                }
                return { ...financialBody(values), ...(data.amendments.length ? { termsVersion: t?.version ?? 0 } : {}),
                    projectId: terms?.project_id ?? null, centerId: terms?.center_id ?? null };
            }}>
            <div className="col-12">По договору без НДС <Money value={s.planned_revenue} /> · Вручную <Money value={card.total_direct_cost} /> · Из ОПиУ <Money value={s.allocated_cost} /> · Ожидаемая прибыль <Money value={s.estimated_profit} /> · Доступный аванс <Money value={s.advance} /></div>
            {partial && <SaleFields card={card} data={data} />}
            <Field name="kind" label="Основание" options={Object.entries(kinds).map(([id, name]) => ({ id, name }))} />
            <Field name="number" label="Номер первичного документа" />
            <Field name="gross" label="По документу с НДС, ₽" value={partial ? s.unrealized : card.total_amount} />
            <Field name="signedAt" label="Дата подписания" date />
            <Field name="recognizedAt" label="Дата признания" date value={card.recognized_at} />
            <Field name="taxDate" label="Дата начисления НДС" date value={card.recognized_at} />
            <Field name="dueDate" label="Срок оплаты" date />
            <Field name="categoryId" label="Статья выручки ОПиУ" options={choices.categories.filter(c => c.flow === 'INCOME')} />
            {card.charges.length > 0 && <>
                <div className="col-12">В новый документ войдут только ручные затраты. Сверьте их с уже распределёнными строками ОПиУ.</div>
                {card.charges.filter(c => c.expenseCategoryId).map(c => <div key={c.id}>{c.charge_type} · {choices.categories.find(option => option.id === c.expenseCategoryId)?.name ?? 'Статья удалена'}</div>)}
                {Array.from(new Map(card.charges.filter(c => !c.expenseCategoryId).map(c => [c.charge_type_id, c.charge_type]))).map(([id, name]) =>
                    id && <Field key={id} name={'expenseCategory.' + id} label={'Статья ОПиУ · ' + name} value={choices.expenseMappings[id]} options={choices.categories.filter(c => c.flow === 'EXPENSE')} />)}
                {!partial && <Field name="confirmedCost" label="Подтверждаю ещё не учтённые расходы, ₽" />}
            </>}
            <Currency />
        </Action>}
    </>;
    if (section === 'Деньги') return <Payments data={data} save={save} canWrite={Boolean(choices && confirmed)} />;
    if (section === 'НДС') return <>
        <Metrics entries={[[ 'С реализации', s.vat ], ['С авансов за вычетом возвратов', s.advance_vat], ['Сторно при возврате аванса', s.refund_vat], ['При зачёте аванса', s.offset_vat], ['Входной в ОПиУ', s.input_vat], ['Подтверждённый вычет в ОПиУ', s.deductible]]} />
        <h3>Расходы по сделке</h3>
        {card.charges.length === 0 && <p>Прямых расходов нет.</p>}
        {card.charges.map(c => <div className="mb-3" key={c.id}>
            {c.charge_type} · Входной НДС <Money value={c.inputVat} /> · Вычет <Money value={c.deductibleVat} /> · В затратах <Money value={c.cost ?? c.amount} />
            {choices && card.status !== 'cancelled' && !current && c.inputVat != null && c.deductibleVat == null &&
                <Action path="/charges/deduction" label="Подтвердить вычет" extra={{ chargeId: c.id }} save={save}><Field label="К вычету, ₽" name="deductibleVat" /></Action>}
        </div>)}
        {current && <p>Для изменения вычета сначала отмените проведение в открытом периоде.</p>}
    </>;
    return <>
        {data.schedule.length === 0 && <p>Плановых поступлений нет.</p>}
        {data.schedule.map(({ id, planned_at, gross, calendar, category_id }) => <p key={id}>
            {formatDateRu(planned_at)} · <Money value={gross} /> · {calendar ? states[calendar.status] : 'Не найден в календаре'}
            {calendar && (calendar.expected_at !== planned_at || calendar.amount !== gross || calendar.currency !== 'RUB' || calendar.cashflow_category_id !== category_id || calendar.counterparty_id !== card.counterparty?.id)
                && <span className="text-warning"> Проверьте изменения в календаре — {formatDateRu(calendar.expected_at ?? '—')} <Amount value={calendar.amount} currency={calendar.currency} /></span>}
        </p>)}
        {choices && confirmed && <Action path="/schedule" label="Добавить в платёжный календарь" save={save}>
            <Field name="plannedAt" label="Дата поступления" date />
            <Field name="gross" label="Сумма с НДС, ₽" />
            <Field name="categoryId" label="Статья поступлений ДДС" options={choices.cashCategories} />
            <Currency />
        </Action>}
    </>;
}

function Payments({ data, save, canWrite }: { data: FinancialCard; save: Props['save']; canWrite: boolean }): JSX.Element {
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

function Currency(): JSX.Element {
    return <label className="col-12"><input type="checkbox" className="form-check-input me-2" name="currency" value="RUB" required />Подтверждаю расчёты в рублях</label>;
}

function ExpenseTitle({ line }: { line: ExpenseLine }): JSX.Element {
    return <a href={'/documents/' + line.document_id}>{line.supplier ?? 'Без поставщика'} · {line.category} · № {line.number ?? '—'}</a>;
}

function CostSources({ card, save, allocations }: Pick<Props, 'card' | 'save'> & Pick<FinancialCard, 'allocations'>): JSX.Element {
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const [selected, select] = useState('');
    const { data, error, loading, reload } = useResource<CostPage>(
        cardUrl(card.id) + '/cost-sources?' + new URLSearchParams({ q: query, page: String(page) }),
    );
    const used = new Set(allocations.filter(a => !a.detached_at).map(a => a.operation_id));
    return <div className="border-top pt-3">
        <h3>Распределить расход из ОПиУ</h3>
        <form className="d-flex gap-2 mb-3" onSubmit={e => {
            e.preventDefault();
            setQuery(String(new FormData(e.currentTarget).get('q')).trim());
            setPage(1);
            select('');
        }}>
            <input className="form-control" name="q" maxLength={100} placeholder="Поставщик, статья или номер" aria-label="Поиск по ОПиУ" />
            <button type="submit" className="btn">Найти</button>
        </form>
        {loading ? <p role="status">Загрузка расходов…</p> : error ? <p role="alert">{error} <button type="button" className="btn" onClick={reload}>Повторить</button></p> : data && <>
            {!data.items.length && <p>Подходящих расходов в рублях нет.</p>}
            {data.items.map(line => <div className="py-2 border-bottom text-break" key={line.operation_id}>
                <ExpenseTitle line={line} /> · {formatDateRu(line.incurred_on)}
                <div>По строке <Money value={line.amount} /> · Остаток <Money value={line.available} /></div>
                {used.has(line.operation_id) ? <span>Уже распределено в эту сделку</span> : line.available !== '0.00' &&
                    (selected === line.operation_id ? <Action path="/costs" label="Распределить" extra={{ documentId: line.document_id, operationId: selected }} save={save}>
                        <Field name="amount" label="В эту сделку, ₽" value={line.available} />
                    </Action> : <button type="button" className="btn btn-sm" onClick={() => select(line.operation_id)}>Выбрать</button>)}
            </div>)}
            {(page > 1 || data.more) && <div className="mt-2 d-flex gap-2">
                <button className="btn btn-sm" type="button" disabled={page === 1} onClick={() => setPage(page - 1)}>Назад</button>
                <button className="btn btn-sm" type="button" disabled={!data.more} onClick={() => setPage(page + 1)}>Далее</button>
            </div>}
        </>}
    </div>;
}

function Corrections({ card, sale, changes, canWrite, save }: {
    card: DealCard; sale: FinancialCard['sales'][number]; changes: FinancialCard['corrections'];
    canWrite: boolean; save: Props['save'];
}): JSX.Element {
    const items = card.items.filter(item => !sale.breakdown || sale.breakdown.lines[item.id]);
    return <>
        {changes.map(c => <div key={c.id} className="mt-3 border-start ps-3">
            <strong>Корректировка № {c.number} от {formatDateRu(c.signed_at)} · <Money value={c.gross} /></strong>
            <div>{c.reason} · Изменение НДС <Money value={c.vat} /></div>
            {c.credit_used !== '0.00' && <div>Зачтено переплаты <Money value={c.credit_used} /></div>}
            {Object.entries(c.lines).map(([id, part]) => <div key={id} className="text-secondary">
                {items.find(i => i.id === id)?.name} · <Money value={part.gross} /> · {part.rate == null ? 'Без НДС' : 'НДС ' + part.rate + '%'}
            </div>)}
            {c.finance_id && <a href={'/documents/' + c.finance_id}>Документ корректировки ОПиУ</a>}
        </div>)}
        {canWrite && <details className="mt-2">
            <summary>Изменить стоимость акта</summary>
            <p className="mt-2">Укажите разницу с НДС по подписанному документу. Пустые позиции и затраты сохранятся. Выручка и НДС изменятся на дату подписи.</p>
            <p>Уменьшение сверх долга создаст сумму к возврату. Увеличение сначала зачтёт переплату этого акта, затем свободные авансы сделки по датам.</p>
            <Action path="/corrections" label="Провести корректировку" save={save} extra={{ saleId: sale.id }}>
                <Field name="number" label="Номер корректировки" />
                <Field name="signedAt" label="Дата подписания" date />
                <Field name="increase" label="Изменение стоимости" options={[{ id: 'false', name: 'Уменьшить' }, { id: 'true', name: 'Увеличить' }]} />
                {items.map(item => {
                    const base = sale.breakdown?.lines[item.id].gross ?? item.amount;
                    const current = changes.reduce((sum, c) => sum + units(c.lines[item.id]?.gross ?? '0', 2), units(base, 2));
                    const tax = item.vatRate == null ? 'Без НДС' : 'НДС ' + item.vatRate + '%';
                    return <Field key={item.id} name={'lineAmounts.' + item.id} label={item.name + ' · сейчас ' + decimal(current, 2) + ' ₽ · ' + tax + ' · разница, ₽'} optional />;
                })}
                <Field name="reason" label="Причина изменения" />
            </Action>
        </details>}
    </>;
}

function Refund({ available, choices, extra, save }: {
    available: string; choices: FinancialCard['choices']; extra: Body; save: Props['save'];
}): JSX.Element {
    const payments = choices?.outflows.filter(o => units(o.amount, 2) <= units(available, 2)) ?? [];
    return <div className="mt-2">
        {extra.paymentId ? 'Свободный аванс' : 'К возврату покупателю'} · <Money value={available} />
        {choices && <details className="mt-1">
            <summary>{extra.paymentId ? 'Вернуть аванс' : 'Вернуть переплату'}</summary>
            <p className="mt-2">Вся выплата будет связана с этим основанием. {extra.paymentId ? 'НДС аванса будет сторнирован на дату выплаты.' : 'Выручка и НДС уже изменены корректировкой.'}</p>
            {payments.length === 0 ? <p>Нет доступной выплаты в пределах остатка. Проверьте сумму и покупателя в ДДС.</p> :
                <Action path="/refunds" label="Подтвердить возврат" save={save} extra={extra}>
                    <Field name="cashId" label="Выплата из ДДС" options={payments.map(o => ({
                        id: o.id, name: formatDateRu(o.occurred_at) + ' · ' + o.amount + ' ₽ · ' + o.id.slice(-6),
                    }))} />
                    <Field name="reason" label="Причина возврата" />
                </Action>}
        </details>}
    </div>;
}

const contractFields = [
    ['plannedDate', 'planned_date', 'Плановая дата выполнения'],
    ['managerId', 'manager_id', 'Ответственный'],
    ['projectId', 'project_id', 'Проект'],
    ['centerId', 'center_id', 'ЦФО'],
    ['paymentTerms', 'payment_terms', 'Условия оплаты'],
    ['comment', 'comment', 'Комментарий'],
] as const;

function Contract({ card, data, canEdit, save }: Omit<Props, 'preview'> & { data: FinancialCard }): JSX.Element {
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
        const value = t?.[column];
        if (key === 'paymentTerms' || key === 'comment') return <label key={key} className="col-12 col-md-6">
            <span className="form-label">{label}</span>
            <textarea className="form-control" rows={3} name={(draft ? '' : 'changes.') + key} defaultValue={value ?? ''} />
        </label>;
        const list = options[key];
        const missing = list && value && !list.some(o => o.id === value);
        return <Field key={key} label={label} name={(draft ? '' : 'changes.') + key} date={key === 'plannedDate'}
            value={value} options={missing ? [...list, { id: value, name: 'Вне справочника · ' + value }] : list} optional />;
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
