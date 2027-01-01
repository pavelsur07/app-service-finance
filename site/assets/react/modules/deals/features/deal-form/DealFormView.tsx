import { dealHref, DEALS_INDEX } from '../common/dealRoutes.api';
import { useEffect, useRef } from 'react';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { searchCounterparties } from '@/react/shared/lib/searchCounterparties';
import { usePopover } from '@/react/shared/ui/usePopover';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { Amount } from '@/react/shared/ui/Amount';
import { pluralRu } from '@/react/shared/format/plural';
import { FormFooter } from '../common/FormFooter';
import { percent, positions } from '../common/metrics';
import { STATUS_CLASS } from '../common/status';
import type { Fields } from '../common/useSave';
import { optionLabel } from '../deals-list/filters';
import type { Option } from '../deals-list/deals.types';
import { Charges } from './Charges';
import { totals, type FormState } from './form';
import type { DealFormProps } from './DealFormWidget';
import '../common/deals.css';

interface Props {
    props: DealFormProps;
    state: FormState;
    set: (s: FormState) => void;
    locked: boolean;
    open: boolean;
    toggle: (open: boolean) => void;
    party: string;
    setParty: (s: string) => void;
    saved: boolean;
    notice: (n: boolean) => void;
    dirty: boolean;
    busy: boolean;
    fields: Fields;
    message: string;
    submit: () => Promise<void>;
}
export function DealFormView({
    props,
    state,
    set,
    locked,
    open,
    toggle,
    party,
    setParty,
    saved,
    notice,
    dirty,
    busy,
    fields,
    message,
    submit,
}: Props) {
    const { card, types, channels, members, projects, pairs } = props;
    const { header: h, terms: t, charges } = state;
    const picker = usePopover();
    const summary = useRef<HTMLDivElement>(null);
    useEffect(() => {
        summary.current?.focus();
    }, [fields, message]);
    const sum = totals(charges, card?.total_amount ?? '0');
    const back = card ? dealHref(card.id) : DEALS_INDEX;
    const count = Object.entries(t).filter(([k, v]) => k !== 'version' && v).length;
    const entries = Object.entries(fields);
    const feedback = (key: string) => {
        const text = fields[key] ?? fields['header.' + key] ?? fields['terms.' + key];
        return text && <div className="invalid-feedback d-block">{text}</div>;
    };
    function field(
        key: keyof FormState['header'] | Exclude<keyof FormState['terms'], 'version'>,
        label: string,
        options?: readonly Option[],
        hint?: string,
    ) {
        const main = key in h;
        const value = main ? h[key as keyof typeof h] : t[key as Exclude<keyof typeof t, 'version'>];
        const text = key === 'comment' || key === 'paymentTerms';
        const max = key === 'comment' ? 2000 : key === 'paymentTerms' ? 1000 : key === 'contractNumber' ? 64 : 255;
        const change = (v: string) =>
            main
                ? set({ ...state, header: { ...h, [key]: v } })
                : set({ ...state, terms: { ...t, [key]: v, ...(key === 'projectId' ? { centerId: '' } : {}) } });
        const attrs = {
            id: key,
            value,
            disabled: main ? locked : key === 'centerId' && !t.projectId,
            className: (options ? 'form-select' : 'form-control') + (feedback(key) ? ' is-invalid' : ''),
        };
        return (
            <div className={'mb-3' + (text || key === 'title' ? ' vf-docform-fields__wide' : '')}>
                <div className="d-flex justify-content-between">
                    <label htmlFor={key} className="form-label">
                        {label}
                        {main && key !== 'title' && <span className="vf-docform-req">*</span>}
                    </label>
                    {text && (
                        <span className="vf-df-count">
                            {value.length} / {max}
                        </span>
                    )}
                </div>
                {options ? (
                    <select {...attrs} onChange={(e) => change(e.target.value)}>
                        <option value="">{main ? 'Выберите' : 'Не указан'}</option>
                        {value && !options.some((o) => o.id === value) && (
                            <option value={value} disabled>
                                Недоступно, выберите другое
                            </option>
                        )}
                        {options.map((o) => (
                            <option key={o.id} value={o.id}>
                                {o.label}
                            </option>
                        ))}
                    </select>
                ) : text ? (
                    <textarea {...attrs} rows={2} maxLength={max} onChange={(e) => change(e.target.value)} />
                ) : (
                    <input
                        {...attrs}
                        type={key.endsWith('Date') || key === 'recognizedAt' ? 'date' : 'text'}
                        maxLength={max}
                        onChange={(e) => change(e.target.value)}
                    />
                )}
                {feedback(key) || (hint && <div className="form-hint">{hint}</div>)}
            </div>
        );
    }
    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <ol className="breadcrumb">
                        <li className="breadcrumb-item">Сделки</li>
                        <li className="breadcrumb-item">
                            <a href={DEALS_INDEX}>Реестр сделок</a>
                        </li>
                        <li className="breadcrumb-item active">{card?.number ?? 'Новая сделка'}</li>
                    </ol>
                    <h1>{card ? 'Изменить сделку' : 'Новая сделка'}</h1>
                    <p className="vf-ops-head__lead">
                        {card
                            ? 'Шапка, условия и прямые расходы сделки. Сумма считается из позиций — их меняют в карточке.'
                            : 'Номер присвоится при создании. Позиции и расходы добавите в карточке сделки.'}
                    </p>
                </div>
            </div>
            {saved && (
                <NoticeBar notice={{ text: 'Изменения сохранены', variant: 'success' }} onClose={() => notice(false)} />
            )}
            {(entries.length > 0 || message) && (
                <div ref={summary} tabIndex={-1} role="alert" className="alert alert-danger vf-docform-summary">
                    <div>
                        {entries.length
                            ? 'Проверьте ' + entries.length + ' ' + pluralRu(entries.length, ['поле', 'поля', 'полей'])
                            : message}
                        <ul>
                            {entries.map(([key, text]) => {
                                const index = charges.findIndex((c) => key.startsWith('charges[' + c.id + ']'));
                                return (
                                    <li key={key}>
                                        {index < 0 ? '' : 'Расход ' + (index + 1) + ': '}
                                        {text}
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                </div>
            )}
            {locked && (
                <div className="alert alert-info vf-df-lock">
                    <i className="ti ti-lock" />
                    {card?.status === 'cancelled'
                        ? 'Сделка отменена. Изменения недоступны.'
                        : 'Сделка подтверждена. Основные поля, позиции и расходы изменить нельзя. Перейдите на вкладку «Договор» для оформления допсоглашения.'}
                </div>
            )}
            <form
                className="vf-docform-grid vf-docform-grid--aside vf-df"
                noValidate
                onSubmit={(e) => {
                    e.preventDefault();
                    if (!busy && (!card || dirty)) void submit();
                }}
            >
                <div className="vf-docform-main">
                    <section className="card vf-docform-section">
                        <div className="card-header">
                            <h2 className="card-title">Основное</h2>
                        </div>
                        <fieldset disabled={busy} className="card-body vf-docform-fields">
                            {field(
                                'title',
                                'Название',
                                undefined,
                                'Чтобы найти сделку в списке. Если не заполнить, будет видно тип и канал.',
                            )}
                            {field('type', 'Тип сделки', types)}
                            {field('channel', 'Канал', channels, 'Откуда пришла продажа — для разреза маржи.')}
                            {field(
                                'recognizedAt',
                                'Дата признания',
                                undefined,
                                'В этом месяце выручка сделки попадёт в ОПиУ.',
                            )}
                            <div className="vf-docform-fields__wide">
                                <label htmlFor="party" className="form-label">
                                    Контрагент
                                </label>
                                <div className="dropdown vf-df-party" ref={picker.rootRef}>
                                    <button
                                        type="button"
                                        className={'form-control vf-df-picker' + (party ? '' : ' is-none')}
                                        disabled={locked}
                                        ref={picker.buttonRef}
                                        onClick={picker.toggle}
                                        id="party"
                                        aria-expanded={picker.open}
                                    >
                                        <span className="vf-df-party__name">{party || 'Без контрагента'}</span>
                                        <i className="ti ti-chevron-down ms-auto" />
                                    </button>
                                    {picker.open && (
                                        <div
                                            className="dropdown-menu show vf-ops-pop vf-df-pop"
                                            onKeyDown={(e) => {
                                                if (e.key === 'Enter' && e.target instanceof HTMLInputElement)
                                                    e.preventDefault();
                                            }}
                                            role="dialog"
                                            aria-label="Выбор контрагента"
                                        >
                                            <ListPicker
                                                items={[]}
                                                selectedId={h.counterpartyId}
                                                allLabel="Без контрагента"
                                                search={{
                                                    load: searchCounterparties,
                                                    placeholder: 'Название или ИНН',
                                                    ariaLabel: 'Название или ИНН',
                                                    emptyText: 'Не найдено',
                                                }}
                                                onSelect={(item) => {
                                                    setParty(item?.label ?? '');
                                                    set({ ...state, header: { ...h, counterpartyId: item?.id ?? '' } });
                                                    picker.close();
                                                }}
                                            />
                                            <a
                                                className="dropdown-item"
                                                href={props.newPartyUrl}
                                                target="_blank"
                                                rel="noopener"
                                            >
                                                Новый контрагент ↗
                                            </a>
                                        </div>
                                    )}
                                </div>
                                {feedback('counterpartyId') || (
                                    <div className="form-hint">Можно оставить пустым — например, для розничных продаж.</div>
                                )}
                            </div>
                        </fieldset>
                    </section>
                    <section className="card vf-docform-section">
                        <div className="card-header vf-df-terms-h">
                            <button type="button" className="vf-df-terms" aria-expanded={open} onClick={() => toggle(!open)}>
                                <i className={'ti ti-chevron-' + (open ? 'down' : 'right')} />
                                <span>
                                    <b>Договор и условия</b>
                                    <small>
                                        {card || count
                                            ? 'Заполнено полей: ' + count
                                            : 'Необязательно: договор, ответственный, проект, условия оплаты'}
                                    </small>
                                </span>
                            </button>
                        </div>
                        {open && (
                            <fieldset
                                className="card-body vf-docform-fields"
                                disabled={busy || card?.status === 'cancelled'}
                            >
                                {field('contractNumber', 'Номер договора')}
                                {field('contractDate', 'Дата договора')}
                                {field(
                                    'plannedDate',
                                    'Плановая дата исполнения',
                                    undefined,
                                    'Для платёжного календаря и контроля сроков.',
                                )}
                                {field('managerId', 'Ответственный', members)}
                                {field(
                                    'projectId',
                                    'Проект',
                                    projects.map((p) => ({ id: p.id, label: p.name })),
                                )}
                                {field(
                                    'centerId',
                                    'ЦФО',
                                    pairs
                                        .filter((p) => p.projectDirectionId === t.projectId)
                                        .map((p) => ({ id: p.responsibilityCenterId, label: p.responsibilityCenterName })),
                                )}
                                {field('paymentTerms', 'Условия оплаты')}
                                {field('comment', 'Комментарий')}
                            </fieldset>
                        )}
                    </section>
                </div>
                <aside className="vf-docform-aside">
                    <section className="card vf-docform-section">
                        <div className="card-header">
                            <h2 className="card-title">{card ? 'Сделка' : 'Что дальше'}</h2>
                            {card && (
                                <span className={'ms-auto badge ' + STATUS_CLASS[card.status]}>
                                    {optionLabel(props.statuses, card.status)}
                                </span>
                            )}
                        </div>
                        <div className="card-body">
                            {card ? (
                                <>
                                    <dl className="vf-df-facts">
                                        <div>
                                            <dt>Номер</dt>
                                            <dd className="vf-df-mono">{card.number}</dd>
                                        </div>
                                        <div>
                                            <dt>Сумма, ₽</dt>
                                            <dd>
                                                <Amount value={card.total_amount} />
                                            </dd>
                                        </div>
                                        <div>
                                            <dt>Прямые расходы, ₽</dt>
                                            <dd>
                                                <Amount value={sum.cost} />
                                            </dd>
                                        </div>
                                        <div>
                                            <dt>Маржа, ₽</dt>
                                            <dd className={Number(sum.margin) < 0 ? 'is-neg' : ''}>
                                                <Amount value={sum.margin} />
                                                <span className="vf-dl-tot__pct">
                                                    {percent(sum.margin, card.total_amount)}
                                                </span>
                                            </dd>
                                        </div>
                                    </dl>
                                    <p className="vf-df-note">
                                        {positions(card.items.length)} · {charges.length}{' '}
                                        {pluralRu(charges.length, ['расход', 'расхода', 'расходов'])}. Позиции и оплаты
                                        меняются в карточке сделки.
                                    </p>
                                    <a className="btn w-100" href={back}>
                                        Открыть карточку сделки
                                    </a>
                                </>
                            ) : (
                                <ol className="vf-df-steps">
                                    {[
                                        ['Создайте сделку', 'Она сохранится черновиком и не попадёт в отчёты.'],
                                        ['Добавьте позиции', 'Товары, услуги, работы — из них считается сумма.'],
                                        ['Добавьте прямые расходы', 'Доставка, монтаж, субподряд — и станет видна маржа.'],
                                        ['Подтвердите сделку', 'После этого она попадёт в ОПиУ и реестр оплат.'],
                                    ].map(([label, hint], i) => (
                                        <li className={i === 0 ? 'is-now' : ''} key={label}>
                                            <b>{label}</b>
                                            <span>{hint}</span>
                                        </li>
                                    ))}
                                </ol>
                            )}
                        </div>
                    </section>
                </aside>
                {card && (
                    <Charges
                        props={props}
                        locked={locked}
                        busy={busy}
                        rows={charges}
                        fields={fields}
                        sum={sum}
                        set={(rows) => set({ ...state, charges: rows })}
                    />
                )}
                <FormFooter
                    back={back}
                    busy={busy}
                    dirty={dirty}
                    createLabel={card ? undefined : 'Создать сделку'}
                    disabled={card?.status === 'cancelled'}
                />
            </form>
        </>
    );
}
