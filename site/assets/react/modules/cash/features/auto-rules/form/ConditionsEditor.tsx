import { ReferenceField } from '@/react/shared/reference-picker';
import { FieldError } from '@/react/shared/ui/FieldError';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import type { RuleForm } from '../common/autoRules.api';
import { availableFields, CARD_OPERATIONS, conditionErrorKey, operatorsOf, valueControl } from './conditions';
import type { ConditionDraft, Version } from './conditions';
import { DirectoryReference } from '@/react/shared/reference-picker/References';

export interface ConditionsEditorProps {
    form: RuleForm;
    version: Version;
    conditions: readonly ConditionDraft[];
    /** id контрагента → подпись. */
    counterpartyLabels: ReadonlyMap<string, string>;
    /** Ошибки по ключам `errorsByKey`. */
    errors: Readonly<Record<string, string>>;
    summary: readonly string[];
    /** «Условие добавлено.» / «Условие удалено.» — для экранного диктора. */
    status: string;
    onChange: (key: number, patch: Partial<Omit<ConditionDraft, 'key'>>) => void;
    onCounterparty: (key: number, item: PickerItem | null) => void;
    onAdd: () => void;
    onRemove: (key: number) => void;
}

/** Id контрола строки условия — по нему фокус на поле добавленного условия. */
export const conditionControlId = (key: number, name: string): string => `auto-rule-condition-${key}-${name}`;

/** Строки условий (`_condition_row.html.twig`), сводка и статус — бывший Stimulus `auto-rule-conditions`. */
export function ConditionsEditor(props: ConditionsEditorProps): JSX.Element {
    return (
        <>
            {/* Метки один раз шапкой; на мобильном шапка скрыта, видны метки полей. */}
            <div className="row g-2 d-none d-md-flex text-muted small condition-head" aria-hidden="true">
                <div className="col-md-auto condition-ordinal-head">&nbsp;</div>
                <div className="col-md-2">Группа</div>
                <div className="col-md-3">Поле операции</div>
                <div className="col-md-2">Оператор</div>
                <div className="col-md">Значение</div>
                <div className="col-md-auto condition-actions-head">&nbsp;</div>
            </div>
            <div>
                {props.conditions.map((condition, index) => <ConditionRow key={condition.key} {...props} condition={condition} number={index + 1} />)}
            </div>
            <button type="button" className="btn btn-sm btn-secondary mt-2" onClick={props.onAdd}>+ Добавить условие</button>
            <div className="small text-secondary mt-2 text-break" aria-live="polite">
                {props.summary.map((line) => <div key={line}>{line}</div>)}
            </div>
            <span className="visually-hidden" aria-live="polite">{props.status}</span>
        </>
    );
}

interface ControlAttrs {
    id: string;
    'aria-invalid': true | undefined;
    'aria-describedby': string | undefined;
}

interface ConditionRowProps extends ConditionsEditorProps {
    condition: ConditionDraft;
    number: number;
}

function ConditionRow({ form, version, condition: c, number, counterpartyLabels, errors, onChange, onCounterparty, onRemove }: ConditionRowProps): JSX.Element {
    const { options, condition_labels: labels } = form;
    const kind = valueControl(options, version, c.field, c.operator);
    const allowed = operatorsOf(options.fields.find((f) => f.value === c.field), version);
    const visible = new Set(['group', 'field', ...(kind.hideOperator ? [] : ['operator']), {
        counterparty: 'counterparty', money_account: 'moneyAccount', none: '', phrases: 'value', card_operation: 'value', date: 'value', text: 'value',
    }[kind.control], ...(kind.range ? ['valueTo'] : [])]);
    // Ошибка скрытого контрола или всей строки — под строкой, чтобы не потерялась.
    const rest = Object.entries(errors)
        .filter(([path]) => path === conditionErrorKey(c.key) || (path.startsWith(`${conditionErrorKey(c.key)}.`) && !visible.has(path.slice(conditionErrorKey(c.key).length + 1))))
        .map(([, message]) => message);
    const label = (name: string): string => labels[name]?.label ?? '';
    /** id и связь с ошибкой. */
    const attrs = (name: string): ControlAttrs => {
        const id = conditionControlId(c.key, name);
        const invalid = errors[conditionErrorKey(c.key, name)] !== undefined;

        return { id, 'aria-invalid': invalid ? true : undefined, 'aria-describedby': invalid ? `${id}-error` : undefined };
    };
    // Имя для диктора: метка видна только на мобильном. У пилюли контрагента имя — её текст.
    const control = (name: string, className = 'form-control'): ControlAttrs & { className: string; 'aria-label': string } => ({
        ...attrs(name),
        'aria-label': `${label(name)}, условие ${number}`,
        className: errors[conditionErrorKey(c.key, name)] === undefined ? className : `${className} is-invalid`,
    });
    const cell = (name: string, body: JSX.Element, className = ''): JSX.Element => {
        const error = errors[conditionErrorKey(c.key, name)];

        return (
            <div className={className}>
                <label className="form-label d-md-none" htmlFor={conditionControlId(c.key, name)}>{label(name)}</label>
                {body}
                {error !== undefined && <FieldError id={`${conditionControlId(c.key, name)}-error`}>{error}</FieldError>}
            </div>
        );
    };
    const text = (name: 'value' | 'value_to', formName: string, date: boolean): JSX.Element => (
        <input
            {...control(formName)}
            type={date ? 'date' : 'text'}
            inputMode={kind.inputMode}
            placeholder={name === 'value' ? kind.placeholder : undefined}
            maxLength={name === 'value' ? 255 : undefined}
            value={c[name]}
            onChange={(e) => onChange(c.key, { [name]: e.target.value })}
        />
    );

    return (
        <div className="condition-row border-top py-2">
            <div className="row g-2 align-items-end">
                <div className="col-12 col-md-auto d-flex align-items-center">
                    <span className="badge bg-secondary-lt condition-ordinal" aria-label={`Условие ${number}`}>{number}</span>
                </div>
                {cell('group', (
                    <select {...control('group', 'form-select')} value={c.group} onChange={(e) => onChange(c.key, { group: e.target.value as ConditionDraft['group'] })}>
                        {options.groups.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                    </select>
                ), 'col-12 col-md-2')}
                {cell('field', (
                    <select {...control('field', 'form-select')} value={c.field} onChange={(e) => onChange(c.key, { field: e.target.value })}>
                        {availableFields(options.fields, version).map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                    </select>
                ), 'col-12 col-md-3')}
                {!kind.hideOperator && cell('operator', (
                    <select {...control('operator', 'form-select')} value={c.operator} onChange={(e) => onChange(c.key, { operator: e.target.value })}>
                        {options.operators.filter((o) => allowed.includes(o.value)).map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                    </select>
                ), 'col-12 col-md-2')}
                {/* Ровно один набор значения; без оператора «Значение» растягивается само. */}
                <div className={kind.control === 'money_account' || kind.control === 'counterparty' ? 'vf-reference-column' : 'col-12 col-md'}>
                    <div className="d-flex gap-2">
                        {kind.control === 'counterparty' && cell('counterparty', (
                            <DirectoryReference
                                value={c.counterparty_id}
                                valueLabel={counterpartyLabels.get(c.counterparty_id)}
                                placeholder={labels.counterparty?.placeholder ?? 'Не выбран'}
                                onParty={(item) => onCounterparty(c.key, item)}
                                buttonProps={attrs('counterparty')}
                            />
                        ), 'flex-fill')}
                        {kind.control === 'money_account' && cell('moneyAccount', (
                            <ReferenceField
                                buttonProps={attrs('moneyAccount')}
                                dictionary="accounts"
                                items={options.money_accounts.map((o) => ({ id: o.value, label: o.label }))}
                                value={c.money_account_id}
                                placeholder={labels.moneyAccount?.placeholder ?? 'Выберите счёт'}
                                allLabel="Без счёта"
                                onChange={(money_account_id) => onChange(c.key, { money_account_id })}
                            />
                        ), 'flex-fill')}
                        {kind.control === 'phrases' && cell('value', (
                            <textarea {...control('value')} rows={3} placeholder={kind.placeholder} maxLength={255} value={c.value} onChange={(e) => onChange(c.key, { value: e.target.value })} />
                        ), 'flex-fill')}
                        {kind.control === 'card_operation' && cell('value', (
                            <select {...control('value', 'form-select')} value={c.value} onChange={(e) => onChange(c.key, { value: e.target.value })}>
                                <option value="">Выберите вид операции</option>
                                {CARD_OPERATIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                            </select>
                        ), 'flex-fill')}
                        {(kind.control === 'date' || kind.control === 'text') && cell('value', text('value', 'value', kind.control === 'date'), 'flex-fill')}
                        {kind.range && cell('valueTo', text('value_to', 'valueTo', c.field === 'DATE'), 'flex-fill')}
                    </div>
                </div>
                <div className="col-12 col-md-auto">
                    <button type="button" className="btn btn-icon btn-ghost-danger" aria-label={`Удалить условие ${number}`} title="Удалить условие" onClick={() => onRemove(c.key)}>
                        <i className="ti ti-trash" aria-hidden="true" />
                    </button>
                </div>
            </div>
            {rest.map((message) => <FieldError key={message}>{message}</FieldError>)}
        </div>
    );
}
