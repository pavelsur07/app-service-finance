import { ReferenceField } from '@/react/shared/reference-picker';
import { FieldError } from '@/react/shared/ui/FieldError';
import type { ReactNode } from 'react';
import { CategoryReference, DirectoryReference } from '@/react/shared/reference-picker/References';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { currencySymbol } from '@/react/shared/format/amount';
import { cn } from '@/react/shared/lib/cn';
import type { Card, FormOptions } from './operation.api';
import { DESCRIPTION_LIMIT, FIELD_LABELS, formatAmount } from './operationForm';
import type { FieldErrors, FieldName, OperationState } from './operationForm';

export interface OperationFieldsProps {
    /** null — новая операция. */
    card: Card | null;
    options: FormOptions;
    state: OperationState;
    errors: FieldErrors;
    disabled: boolean;
    counterpartyLabel: string | undefined;
    categoryNote: string | null;
    onField: (patch: Partial<OperationState>) => void;
    onCounterparty: (item: PickerItem | null) => void;
}

const CURRENCY_NAMES: Readonly<Record<string, string>> = { RUB: 'российский рубль', USD: 'доллар США', EUR: 'евро', KZT: 'казахстанский тенге' };
const DIRECTIONS = [
    { value: 'INFLOW', label: 'Приток', modifier: 'in', icon: 'down' },
    { value: 'OUTFLOW', label: 'Отток', modifier: 'out', icon: 'up' },
] as const;

const fieldId = (name: FieldName): string => `dds-op-${name}`;

/** Карточки «Операция» и «Аналитика» — общие для создания и правки. */
export function OperationFields({ card, options, state, errors, disabled, counterpartyLabel, categoryNote, onField, onCounterparty }: OperationFieldsProps): JSX.Element {
    const currency = options.accounts.find((account) => account.id === state.money_account_id)?.currency ?? card?.currency ?? 'RUB';
    const multiSplit = card !== null && card.splits.length > 1;
    // Архивный ЦФО операции остаётся в списке, пока он выбран.
    const center = card?.responsibility_center ?? null;
    const centers = center === null || options.responsibility_centers.some((option) => option.id === center.id)
        ? options.responsibility_centers
        : [{ id: center.id, label:center.label, archived:true }, ...options.responsibility_centers];

    const attrs = (name: FieldName, hint?: string): { id: string; 'aria-invalid': true | undefined; 'aria-describedby': string | undefined } => {
        const described = [errors[name] !== undefined && `${fieldId(name)}-error`, hint].filter(Boolean).join(' ');

        return { id: fieldId(name), 'aria-invalid': errors[name] === undefined ? undefined : true, 'aria-describedby': described === '' ? undefined : described };
    };
    const input = (name: FieldName, base = 'form-control'): string => cn(base, 'dds-op__input', errors[name] !== undefined && 'is-invalid');
    const error = (name: FieldName): ReactNode => errors[name] !== undefined && <FieldError id={`${fieldId(name)}-error`}>{errors[name]}</FieldError>;
    const field = (name: FieldName, control: ReactNode, { wide = false, required = false, aside = null }: { wide?: boolean; required?: boolean; aside?: ReactNode } = {}): JSX.Element => {
        const label = <label className={cn('form-label dds-op__label', required && 'required')} htmlFor={fieldId(name)}>{FIELD_LABELS[name]}</label>;

        return (
            <div className={cn('dds-op__field', wide && 'dds-op__field--wide')}>
                {aside === null ? label : <div className="dds-op__label-row">{label}{aside}</div>}
                {control}
                {error(name)}
            </div>
        );
    };

    return (
        <fieldset className="dds-op__fieldset" disabled={disabled}>
            <section className="dds-card" aria-labelledby="dds-op-main-title">
                <h2 className="dds-card__title" id="dds-op-main-title">Операция</h2>
                <div className="dds-card__grid vf-reference-grid">
                    {field('occurredAt', <input {...attrs('occurredAt')} type="date" className={input('occurredAt')} value={state.occurred_at} onChange={(e) => onField({ occurred_at: e.target.value })} />, { required: true })}
                    {field('moneyAccount', (
                        <ReferenceField
                            buttonProps={attrs('moneyAccount')}
                            dictionary="accounts"
                            items={
                                card && !options.accounts.some((a) => a.id === card.account.id)
                                    ? [...options.accounts, { ...card.account, disabled: true }]
                                    : options.accounts
                            }
                            placeholder={options.accounts.length ? 'Выберите счёт' : 'Нет счетов'}
                            value={state.money_account_id}
                            onChange={(money_account_id) => onField({ money_account_id })}
                        />
                    ), { required: true })}
                    <fieldset className="dds-op__field">
                        <legend className="form-label dds-op__label required">{FIELD_LABELS.direction}</legend>
                        <div className="dds-seg">
                            {DIRECTIONS.map((direction) => (
                                <label key={direction.value} className={`dds-seg__opt dds-seg__opt--${direction.modifier}`}>
                                    <input
                                        type="radio"
                                        className="dds-seg__input"
                                        name="direction"
                                        value={direction.value}
                                        checked={state.direction === direction.value}
                                        aria-invalid={errors.direction === undefined ? undefined : true}
                                        onChange={() => onField({ direction: direction.value })}
                                    />
                                    <span className="dds-seg__text"><i className={`ti ti-arrow-${direction.icon}`} aria-hidden="true" />{direction.label}</span>
                                </label>
                            ))}
                        </div>
                        {error('direction')}
                    </fieldset>
                    {field('amount', (
                        <>
                            <div className="dds-amount">
                                <span className="dds-amount__cur" aria-hidden="true">{currencySymbol(currency)}</span>
                                <input
                                    {...attrs('amount', 'dds-op-currency-hint')}
                                    type="text"
                                    className={cn(input('amount'), 'dds-amount__input')}
                                    inputMode="decimal"
                                    autoComplete="off"
                                    disabled={multiSplit}
                                    value={state.amount}
                                    onChange={(e) => onField({ amount: e.target.value })}
                                    onBlur={() => onField({ amount: formatAmount(state.amount) })}
                                />
                            </div>
                            <div className="dds-op__hint" id="dds-op-currency-hint">Валюта берётся из счёта: {CURRENCY_NAMES[currency] ?? currency} ({currency})</div>
                        </>
                    ), { required: true })}
                </div>
            </section>

            <section className="dds-card" aria-labelledby="dds-op-analytics-title">
                <h2 className="dds-card__title" id="dds-op-analytics-title">Аналитика</h2>
                <div className="dds-card__grid vf-reference-grid">
                    {field('cashflowCategory', multiSplit
                        ? <input {...attrs('cashflowCategory')} type="text" className={input('cashflowCategory')} disabled value={`Несколько статей: ${card.splits.length}`} />
                        : (
                            <>
                                <CategoryReference
                                    categories={options.categories}
                                    value={state.cashflow_category_id}
                                    placeholder="Не распределено"
                                    direction={state.direction === 'INFLOW' ? 'in' : 'out'}
                                    onChange={(id) => onField({ cashflow_category_id: id })}
                                    buttonProps={attrs('cashflowCategory')}
                                />
                                <div className="dds-op__hint" role="status">{categoryNote}</div>
                            </>
                        ), { wide: true })}
                    {field('projectDirection', (
                        <DirectoryReference
                            projects={options.projects}
                            value={state.project_direction_id}
                            placeholder="Без проекта"
                            clearable={(card?.project ?? null) === null}
                            onChange={(id) => onField({ project_direction_id: id })}
                            buttonProps={attrs('projectDirection')}
                        />
                    ))}
                    {field('responsibilityCenterId', (
                        <ReferenceField
                            buttonProps={attrs('responsibilityCenterId')}
                            dictionary="centers"
                            items={centers}
                            value={state.responsibility_center_id}
                            placeholder="Без ЦФО"
                            allLabel={center === null ? 'Без ЦФО' : undefined}
                            onChange={(responsibility_center_id) => onField({ responsibility_center_id })}
                        />
                    ))}
                    {field('counterpartyId', (
                        <DirectoryReference
                            value={state.counterparty_id}
                            valueLabel={counterpartyLabel}
                            placeholder="Не выбран"
                            onParty={onCounterparty}
                            buttonProps={attrs('counterpartyId')}
                        />
                    ), { wide: true })}
                    {field('description', (
                        <textarea {...attrs('description')} className={input('description')} rows={3} maxLength={DESCRIPTION_LIMIT} value={state.description} onChange={(e) => onField({ description: e.target.value })} />
                    ), { wide: true, aside: <span className="dds-op__counter">{state.description.length} из {DESCRIPTION_LIMIT}</span> })}
                </div>
            </section>
        </fieldset>
    );
}
