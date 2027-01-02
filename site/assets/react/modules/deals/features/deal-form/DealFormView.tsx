import { PageHeader } from '@/react/shared/ui/PageHeader';
import { FieldError } from '@/react/shared/ui/FieldError';
import { dealHref, DEALS_INDEX } from '../common/dealRoutes.api';
import { useEffect, useRef } from 'react';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { pluralRu } from '@/react/shared/format/plural';
import { FormFooter } from '../common/FormFooter';
import type { Fields } from '../common/useSave';
import type { Option } from '../deals-list/deals.types';
import { Charges } from './Charges';
import { totals, type FormState } from './form';
import type { DealFormProps } from './DealFormWidget';
import { DealFormAside } from './DealFormAside';
import { DirectoryReference } from '@/react/shared/reference-picker/References';
import { ReferenceField } from '@/react/shared/reference-picker';
import { DealPair } from '../common/DealPair';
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
        return text && <FieldError>{text}</FieldError>;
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
                : set({ ...state, terms: { ...t, [key]: v } });
        const attrs = {
            id: key,
            value,
            disabled: main && locked,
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
            <PageHeader
                breadcrumbs={['Сделки', <a href={DEALS_INDEX}>Реестр сделок</a>, card?.number ?? 'Новая сделка']}
                title={card ? 'Изменить сделку' : 'Новая сделка'}
                lead={card
                    ? 'Шапка, условия и прямые расходы сделки. Сумма считается из позиций — их меняют в карточке.'
                    : 'Номер присвоится при создании. Позиции и расходы добавите в карточке сделки.'}
            />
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
                        <fieldset disabled={busy} className="card-body vf-docform-fields vf-reference-grid">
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
                                <label htmlFor="party" className="form-label">Контрагент</label>
                                <DirectoryReference
                                    buttonProps={{ id: 'party', 'aria-invalid': Boolean(feedback('counterpartyId')) }}
                                    placeholder="Без контрагента"
                                    value={h.counterpartyId}
                                    valueLabel={party}
                                    disabled={locked}
                                    onParty={(item) => {
                                        setParty(item?.label ?? '');
                                        set({ ...state, header: { ...h, counterpartyId: item?.id ?? '' } });
                                    }}
                                />
                                {feedback('counterpartyId')}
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
                                className="card-body vf-docform-fields vf-reference-grid"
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
                                <div className="mb-3">
                                    <label className="form-label" htmlFor="managerId">Ответственный</label>
                                    <ReferenceField
                                        items={members}
                                        dictionary="members"
                                        value={t.managerId}
                                        allLabel="Не указан"
                                        placeholder="Не указан"
                                        buttonProps={{ id: 'managerId', 'aria-invalid': Boolean(feedback('managerId')) }}
                                        onChange={(managerId) => set({ ...state, terms: { ...t, managerId } })}
                                    />
                                    {feedback('managerId')}
                                </div>
                                <DealPair projects={projects} pairs={pairs} value={{projectId:t.projectId,centerId:t.centerId}}
                                    errors={{ projectId: feedback('projectId'), centerId: feedback('centerId') }}
                                    requireProject onChange={pair=>set({...state,terms:{...t,...pair}})} />
                                {field('paymentTerms', 'Условия оплаты')}
                                {field('comment', 'Комментарий')}
                            </fieldset>
                        )}
                    </section>
                </div>
                <DealFormAside
                    card={card}
                    statuses={props.statuses}
                    sum={sum}
                    chargeCount={charges.length}
                    back={back}
                />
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
