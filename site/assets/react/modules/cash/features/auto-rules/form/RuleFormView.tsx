import { ReferenceField } from '@/react/shared/reference-picker';
import { FieldError } from '@/react/shared/ui/FieldError';
import type { FormEvent, ReactNode, RefObject } from 'react';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { Amount } from '@/react/shared/ui/Amount';
import type { RuleForm, RuleFormPreview } from '../common/autoRules.api';
import { formatDateRu } from '../common/format';
import { PreviewDiagnostics } from '../common/PreviewDiagnostics';
import { PreviewImpact } from '../common/PreviewImpact';
import { ROUTES } from '../common/routes';
import { categoryDirection } from './conditions';
import type { FormState } from './conditions';
import { ConditionsEditor } from './ConditionsEditor';
import type { ConditionsEditorProps } from './ConditionsEditor';
import { CategoryReference, DirectoryReference } from '@/react/shared/reference-picker/References';

export type RuleFormBusy = 'preview' | 'save';

/** Поля правила, ошибки которых показываются у поля; прочие пути (скрытое `action` и т. п.) — сверху. */
const PLACED = ['name', 'priority', 'mode', 'operationType', 'cashflowCategory', 'counterparty', 'projectDirection', 'responsibilityCenterId', 'comparisonVersion', 'conditions'];
const CONDITION_PATH = /^c\d+(\.|$)/;

export interface RuleFormViewProps extends Omit<ConditionsEditorProps, 'version' | 'conditions' | 'onChange' | 'onCounterparty'> {
    state: FormState;
    canWrite: boolean;
    /** Общая ошибка формы, отказ подтверждения, сбой запроса. */
    message: string | null;
    alertRef: RefObject<HTMLDivElement>;
    /** Пояснение сброса статьи при смене типа операции. */
    categoryNote: string | null;
    preview: RuleFormPreview | null;
    /** Значения изменились после проверки — подтверждение снято. */
    stale: boolean;
    busy: RuleFormBusy | null;
    /** Проверка идёт дольше 300 мс — текст о том, что считается. */
    checking: boolean;
    onField: (patch: Partial<Omit<FormState, 'conditions'>>) => void;
    onCounterpartyPicked: (item: PickerItem | null) => void;
    onConditionChange: ConditionsEditorProps['onChange'];
    onConditionCounterparty: ConditionsEditorProps['onCounterparty'];
    onPreview: () => void;
    onSave: () => void;
}

/** Форма правила (бывшие `new|edit.html.twig` + `_form.html.twig`), только пропсы. */
export function RuleFormView(props: RuleFormViewProps): JSX.Element {
    const { form, state, errors, preview, busy, canWrite } = props;
    const { labels, options } = form;
    const placed = options.actions.length > 1 ? [...PLACED, 'action'] : PLACED;
    const misplaced = Object.entries(errors).filter(([path]) => !placed.includes(path) && !CONDITION_PATH.test(path)).map(([, text]) => text);
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        props.onPreview();
    };
    const attrs = (name: string, id: string): { id: string; 'aria-invalid': true | undefined; 'aria-describedby': string | undefined } => {
        const described = [errors[name] !== undefined && `${id}-error`, labels[name]?.help && `${id}-help`].filter(Boolean).join(' ');

        return { id, 'aria-invalid': errors[name] !== undefined ? true : undefined, 'aria-describedby': described === '' ? undefined : described };
    };
    const control = (name: string, id: string, className: string): ReturnType<typeof attrs> & { className: string } => ({
        ...attrs(name, id),
        className: errors[name] === undefined ? className : `${className} is-invalid`,
    });
    const row = (name: string, id: string, body: ReactNode, extra?: ReactNode): JSX.Element => (
        <div className="mb-3">
            <label className="form-label" htmlFor={id}>{labels[name]?.label}</label>
            {body}
            {extra}
            {labels[name]?.help && <small className="form-hint" id={`${id}-help`}>{labels[name]?.help}</small>}
            {errors[name] !== undefined && <FieldError id={`${id}-error`}>{errors[name]}</FieldError>}
        </div>
    );
    const select = (name: string, id: string, value: string, items: readonly { value: string | number; label: string }[], onChange: (value: string) => void, placeholder?: string): JSX.Element => (
        <select {...control(name, id, 'form-select')} value={value} onChange={(e) => onChange(e.target.value)}>
            {placeholder !== undefined && <option value="">{placeholder}</option>}
            {items.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
        </select>
    );
    const source = form.source_transaction;
    const inflow = source?.direction === 'INFLOW';

    return (
        <>
            {form.source_batch !== null && (
                <div className="card mb-3">
                    <div className="card-body">
                        <h3 className="card-title mb-2">Правило из назначения</h3>
                        <p className="mb-2">Статья «{form.source_batch.category_name}», операций: {form.source_batch.count}. В условия попало только то, что у них общее. Правило отключено, пока вы не выберете режим, и действует на новые операции.</p>
                        {!form.values.conditions.some((condition) => condition.field === 'COUNTERPARTY') && (
                            <p className="mb-2"><strong>У операций разные контрагенты, поэтому условие широкое.</strong> Перед сохранением посмотрите в проверке, какие операции оно возьмёт.</p>
                        )}
                        {form.source_batch.examples.length > 0 && (
                            <>
                                <div className="fw-medium">Другие операции этого контрагента</div>
                                <ul className="mb-0">
                                    {form.source_batch.examples.map((example) => (
                                        <li key={example.id}>
                                            {formatDateRu(example.occurred_at)} · {example.description || '—'} · {example.category_name ?? 'без статьи'}
                                            {example.matches ? <strong> — правило возьмёт и её, уточните условия</strong> : ' — правило не возьмёт'}
                                        </li>
                                    ))}
                                </ul>
                            </>
                        )}
                    </div>
                </div>
            )}
            {source !== null && (
                <div className="card mb-3">
                    <div className="card-body">
                        <h3 className="card-title mb-2">Операция-источник</h3>
                        <dl className="row mb-0 small">
                            <dt className="col-sm-3">Дата</dt>
                            <dd className="col-sm-9">{formatDateRu(source.occurred_at)}</dd>
                            <dt className="col-sm-3">Счёт</dt>
                            <dd className="col-sm-9">{source.account_name}</dd>
                            <dt className="col-sm-3">Сумма</dt>
                            <dd className="col-sm-9"><Amount value={source.amount} income={inflow} signed negate={!inflow} currency={source.currency === 'RUB' ? '₽' : source.currency} /></dd>
                            <dt className="col-sm-3">Контрагент</dt>
                            <dd className="col-sm-9">{source.counterparty_name ?? 'Не распознан'}</dd>
                            <dt className="col-sm-3">Назначение</dt>
                            <dd className="col-sm-9">{source.description || '—'}</dd>
                        </dl>
                    </div>
                </div>
            )}
            <div className="card">
                <div className="card-body">
                    <form onSubmit={submit} noValidate>
                        {(props.message !== null || misplaced.length > 0) && (
                            <div className="alert alert-danger" role="alert" tabIndex={-1} ref={props.alertRef}>
                                {props.message !== null && <div>{props.message}</div>}
                                {misplaced.map((text) => <div key={text}>{text}</div>)}
                            </div>
                        )}
                        {/* Без права записи и на время запроса поля недоступны: результат проверки — ровно для отправленного. */}
                        <fieldset disabled={!canWrite || busy !== null}>
                            {row('name', 'auto-rule-name', <input {...control('name', 'auto-rule-name', 'form-control')} type="text" value={state.name} onChange={(e) => props.onField({ name: e.target.value })} />)}
                            {row('priority', 'auto-rule-priority', <input {...control('priority', 'auto-rule-priority', 'form-control')} type="number" step={1} value={state.priority} onChange={(e) => props.onField({ priority: e.target.value })} />)}
                            <div className="row">
                                <div className="col-md-6">
                                    {row('mode', 'auto-rule-mode', select('mode', 'auto-rule-mode', state.mode, options.modes, (mode) => props.onField({ mode: mode as FormState['mode'] })))}
                                    {/* Один вариант действия — поле не показывается, значение уходит как есть. */}
                                    {options.actions.length > 1 && row('action', 'auto-rule-action', select('action', 'auto-rule-action', state.action, options.actions, (action) => props.onField({ action: action as FormState['action'] })))}
                                </div>
                                <div className="col-md-6">
                                    {row('operationType', 'auto-rule-operation-type', select('operationType', 'auto-rule-operation-type', state.operation_type, options.operation_types, (type) => props.onField({ operation_type: type as FormState['operation_type'] })), (
                                        <p className="form-hint">Для сторно выберите «Приток» или «Отток» по направлению операции, затем «Показать все» в списке статей. При выборе «Любое» действует направление статьи.</p>
                                    ))}
                                </div>
                            </div>
                            <div className="vf-reference-grid">
                                <div>
                                    {row('cashflowCategory', 'auto-rule-category', (
                                        <div>
                                            <CategoryReference
                                                categories={options.categories}
                                                value={state.cashflow_category_id}
                                                placeholder={labels.cashflowCategory?.placeholder ?? 'Выберите статью'}
                                                direction={categoryDirection(state.operation_type)}
                                                onChange={(id) => props.onField({ cashflow_category_id: id })}
                                                buttonProps={attrs('cashflowCategory', 'auto-rule-category')}
                                            />
                                        </div>
                                    ), props.categoryNote !== null && <div className="form-hint text-warning" role="status">{props.categoryNote}</div>)}
                                </div>
                                <div>
                                    {row('counterparty', 'auto-rule-counterparty', (
                                        <div>
                                            <DirectoryReference
                                                value={state.counterparty_id}
                                                valueLabel={props.counterpartyLabels.get(state.counterparty_id)}
                                                placeholder={labels.counterparty?.placeholder ?? 'Не выбран'}
                                                onParty={props.onCounterpartyPicked}
                                                buttonProps={attrs('counterparty', 'auto-rule-counterparty')}
                                            />
                                        </div>
                                    ))}
                                </div>
                                <div>
                                    {row('projectDirection', 'auto-rule-project', (
                                        <div>
                                            <DirectoryReference
                                                projects={options.projects}
                                                value={state.project_direction_id}
                                                placeholder={labels.projectDirection?.placeholder ?? 'Не выбрано'}
                                                onChange={(id) => props.onField({ project_direction_id: id })}
                                                buttonProps={attrs('projectDirection', 'auto-rule-project')}
                                            />
                                        </div>
                                    ))}
                                </div>
                                <div>
                                    {row('responsibilityCenterId', 'auto-rule-center', <ReferenceField
                                        buttonProps={attrs('responsibilityCenterId', 'auto-rule-center')}
                                        items={options.responsibility_centers.map((o) => ({ id: o.value, label: o.label }))}
                                        dictionary="centers"
                                        value={state.responsibility_center_id}
                                        placeholder="Не выбран"
                                        allLabel="Не выбран"
                                        onChange={(responsibility_center_id) => props.onField({ responsibility_center_id })}
                                    />)}
                                </div>
                            </div>
                            <fieldset className="mb-3">
                                <legend className="form-label">Условия</legend>
                                <div className="row">
                                    <div className="col-md-6">
                                        {row('comparisonVersion', 'auto-rule-version', select('comparisonVersion', 'auto-rule-version', String(state.comparison_version), options.comparison_versions, (version) => props.onField({ comparison_version: version === '1' ? 1 : 2 })))}
                                    </div>
                                </div>
                                <p className="text-muted small">Должны совпасть все обязательные условия и хотя бы одна альтернатива, если она задана. Любое совпавшее исключение пропускает операцию.</p>
                                {errors.conditions !== undefined && <FieldError className="mb-2" role="alert">{errors.conditions}</FieldError>}
                                <ConditionsEditor
                                    form={form}
                                    counterpartyLabels={props.counterpartyLabels}
                                    errors={errors}
                                    summary={props.summary}
                                    status={props.status}
                                    onAdd={props.onAdd}
                                    onRemove={props.onRemove}
                                    version={state.comparison_version}
                                    conditions={state.conditions}
                                    onChange={props.onConditionChange}
                                    onCounterparty={props.onConditionCounterparty}
                                />
                            </fieldset>
                        </fieldset>
                        <p className="text-muted">Проверка охватывает последние шесть месяцев. Для обработки прошлых операций в списке правил есть отдельное действие.</p>

                        <div aria-live="polite">
                            {props.checking && <p className="text-secondary">Проверяю правило на операциях за последние шесть месяцев…</p>}
                            {props.stale && <p className="text-secondary">Значения изменились после проверки. Проверьте правило снова, чтобы подтвердить.</p>}
                            {preview !== null && <span className="visually-hidden">Проверка готова. Операций за последние шесть месяцев — {preview.preview.scanned}.</span>}
                        </div>
                        {preview !== null && (
                            <>
                                {preview.opposite_direction && (
                                    <div className="alert alert-warning" role="alert">
                                        Направление правила противоположно направлению статьи. Проверьте, что условия выделяют только нужные возвраты или сторно.
                                    </div>
                                )}
                                <PreviewImpact preview={preview.preview} periodLabel="за последние шесть месяцев" />
                                <PreviewDiagnostics preview={preview.preview} />
                            </>
                        )}
                        <div className="btn-list mt-3">
                            {canWrite && (
                                <button type="submit" className="btn btn-outline-primary" disabled={busy !== null}>{busy === 'preview' ? 'Проверяю…' : 'Проверить'}</button>
                            )}
                            {canWrite && preview !== null && (
                                <button type="button" className="btn btn-primary" disabled={busy !== null} onClick={props.onSave}>{busy === 'save' ? 'Сохраняю…' : preview.confirm_label}</button>
                            )}
                            <a className="btn btn-secondary" href={ROUTES.index()}>Отмена</a>
                        </div>
                    </form>
                </div>
            </div>
        </>
    );
}
