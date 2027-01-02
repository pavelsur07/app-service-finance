import { ReferenceField } from '@/react/shared/reference-picker';
import { FieldError } from '@/react/shared/ui/FieldError';
import type { ReactNode } from 'react';
import { currencySymbol } from '@/react/shared/format/amount';
import { cn } from '@/react/shared/lib/cn';
import { formatAmount } from '../operation/operationForm';
import type { FormOptions } from './transfer.api';
import { currencyOf, DESCRIPTION_LIMIT, FIELD_LABELS, sameCurrency, targetAmountOf } from './transferForm';
import type { FieldErrors, FieldName, TransferState } from './transferForm';

export interface TransferFieldsProps {
    options: FormOptions;
    state: TransferState;
    errors: FieldErrors;
    disabled: boolean;
    onField: (patch: Partial<TransferState>) => void;
}

export const fieldId = (name: FieldName): string => `cash-transfer-${name}`;

/** Карточки «Списание» и «Поступление», дата и примечание. */
export function TransferFields({ options, state, errors, disabled, onField }: TransferFieldsProps): JSX.Element {
    const mirrored = sameCurrency(state, options.accounts);
    const attrs = (name: FieldName, hint?: string) => ({
        id: fieldId(name),
        'aria-invalid': errors[name] === undefined ? undefined : true,
        'aria-describedby': cn(errors[name] !== undefined && `${fieldId(name)}-error`, hint) || undefined,
    });
    const input = (name: FieldName, base = 'form-control'): string => cn(base, 'dds-op__input', errors[name] !== undefined && 'is-invalid');
    const field = (name: FieldName, control: ReactNode, { wide = false, required = true, aside = null }: { wide?: boolean; required?: boolean; aside?: ReactNode } = {}): JSX.Element => (
        <div className={cn('dds-op__field', wide && 'dds-op__field--wide')}>
            <div className="dds-op__label-row">
                <label className={cn('form-label dds-op__label', required && 'required')} htmlFor={fieldId(name)}>{FIELD_LABELS[name]}</label>
                {aside}
            </div>
            {control}
            {errors[name] !== undefined && <FieldError id={`${fieldId(name)}-error`}>{errors[name]}</FieldError>}
        </div>
    );
    const account = (name: 'sourceAccount' | 'targetAccount'): JSX.Element => field(name, (
        <ReferenceField
            items={options.accounts.map((a) => ({ ...a, hint: a.currency }))}
            dictionary="accounts"
            buttonProps={attrs(name)}
            placeholder="Выберите счёт"
            allLabel="Выберите счёт"
            value={state[name]}
            onChange={(id) => onField({ [name]: id })}
        />
    ));
    const amount = (name: 'sourceAmount' | 'targetAmount', accountId: string): JSX.Element => {
        const currency = currencyOf(options.accounts, accountId);
        const copy = name === 'targetAmount' && mirrored;

        return field(name, (
            <>
                <div className="dds-amount">
                    <span className="dds-amount__cur" aria-hidden="true">{currency === null ? '—' : currencySymbol(currency)}</span>
                    <input
                        {...attrs(name, `${fieldId(name)}-hint`)}
                        type="text"
                        className={cn(input(name), 'dds-amount__input')}
                        inputMode="decimal"
                        autoComplete="off"
                        placeholder="0,00"
                        readOnly={copy}
                        value={copy ? targetAmountOf(state, options.accounts) : state[name]}
                        onChange={(e) => onField({ [name]: e.target.value })}
                        onBlur={() => {
                            // Без изменений не трогаем: правка поля снимает его ошибку.
                            const formatted = formatAmount(state[name]);
                            if (!copy && formatted !== state[name]) {
                                onField({ [name]: formatted });
                            }
                        }}
                    />
                </div>
                <div className="dds-op__hint" id={`${fieldId(name)}-hint`}>
                    {copy ? 'Счета в одной валюте: равна сумме списания' : currency === null ? 'Валюта берётся из счёта' : `Валюта счёта: ${currency}`}
                </div>
            </>
        ));
    };

    return (
        <fieldset className="dds-op__fieldset" disabled={disabled}>
            {([['source', 'Списание'], ['target', 'Поступление']] as const).map(([side, title]) => (
                <section key={side} className="dds-card" aria-labelledby={`cash-transfer-${side}-title`}>
                    <h2 className="dds-card__title" id={`cash-transfer-${side}-title`}>{title}</h2>
                    <div className="dds-card__grid vf-reference-grid">
                        {account(`${side}Account`)}
                        {amount(`${side}Amount`, state[`${side}Account`])}
                    </div>
                </section>
            ))}
            <section className="dds-card" aria-labelledby="cash-transfer-details-title">
                <h2 className="dds-card__title" id="cash-transfer-details-title">Дата и примечание</h2>
                <div className="dds-card__grid vf-reference-grid">
                    {field('occurredAt', <input {...attrs('occurredAt')} type="date" className={input('occurredAt')} value={state.occurredAt} onChange={(e) => onField({ occurredAt: e.target.value })} />)}
                    {field('description', (
                        <textarea {...attrs('description')} className={input('description')} rows={3} maxLength={DESCRIPTION_LIMIT} value={state.description} onChange={(e) => onField({ description: e.target.value })} />
                    ), { wide: true, required: false, aside: <span className="dds-op__counter">{state.description.length} из {DESCRIPTION_LIMIT}</span> })}
                </div>
            </section>
        </fieldset>
    );
}
