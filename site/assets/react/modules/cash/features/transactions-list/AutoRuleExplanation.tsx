import type { components } from '@/api/schema';
import type { AutoRulePreview } from './transactions.types';

type Rule = components['schemas']['CashAutoRuleExplanation'];

const conditionLabels: Record<string, string> = {
    DESCRIPTION: 'Назначение платежа',
    AMOUNT: 'Сумма',
    DATE: 'Дата',
    COUNTERPARTY: 'Контрагент',
    COUNTERPARTY_NAME: 'Название контрагента',
    INN: 'ИНН',
    MONEY_ACCOUNT: 'Счёт',
    CURRENCY: 'Валюта',
    IMPORT_SOURCE: 'Источник импорта',
    IS_TRANSFER: 'Признак перевода',
    DOCUMENT_TYPE: 'Тип документа',
    MERCHANT_NAME: 'Название продавца в выписке',
    MERCHANT_COUNTERPARTY: 'Распознанный продавец',
    MERCHANT_MCC: 'MCC',
    MERCHANT_TERMINAL: 'Идентификатор терминала',
    CARD_OPERATION: 'Вид карточной операции',
};

const operatorLabels: Record<string, string> = {
    EQUAL: 'равно',
    CONTAINS: 'содержит',
    NOT_CONTAINS: 'не содержит',
    BETWEEN: 'в диапазоне',
    GREATER_THAN: 'больше',
    LESS_THAN: 'меньше',
    ANY_PHRASE: 'содержит любую фразу',
    ALL_WORDS: 'содержит все слова',
    NONE_PHRASES: 'не содержит ни одной фразы',
    STARTS_WITH: 'начинается с',
    ENDS_WITH: 'заканчивается на',
    EMPTY: 'пусто',
    NOT_EMPTY: 'заполнено',
};

const directions: Record<string, string> = { INFLOW: 'Приток', OUTFLOW: 'Отток', ANY: 'Любое' };
const sources = { manual: 'Ручное назначение', ai: 'Назначение ИИ', rule: 'Назначение автоправилом' };

const groupLabels = { REQUIRED: 'Обязательное', ALTERNATIVE: 'Альтернатива', EXCLUSION: 'Исключение' };
const cardKinds = { PURCHASE: 'Покупка', REFUND: 'Возврат' };

interface RuleDetailsProps {
    rule: Rule;
}

function RuleDetails({ rule }: RuleDetailsProps): JSX.Element {
    return (
        <div className="text-break">
            <div className="text-secondary">
                {directions[rule.operation_type] ?? rule.operation_type} · приоритет {rule.priority} · специфичность {rule.specificity} · сравнение текста {rule.comparison_version ?? 1}
            </div>
            {rule.conditions.length > 0 ? (
                <ul className="mb-1">
                    {rule.conditions.map((condition, index) => (
                        <li key={index}>
                            {condition.group && <strong>{groupLabels[condition.group]} · </strong>}
                            {conditionLabels[condition.field] ?? condition.field}{' '}
                            {condition.field === 'INN' ? 'равно' : (operatorLabels[condition.operator] ?? condition.operator)}{' '}
                            {condition.value?.replaceAll('\n', ' · ')}{condition.value_to !== null && ' — ' + condition.value_to}
                        </li>
                    ))}
                </ul>
            ) : <div>Дополнительных условий нет.</div>}
        </div>
    );
}

interface AutoRuleExplanationProps {
    preview: AutoRulePreview;
    transactionId: string;
}

export function AutoRuleExplanation({ preview, transactionId }: AutoRuleExplanationProps): JSX.Element {
    const card = preview.card_payment;
    const rules = new Map(preview.matching_rules.map((rule) => [rule.id, rule]));
    const assignment = preview.assignment;
    const when = assignment === null ? null : new Date(assignment.assigned_at);
    const ruleLabel = (id: string | null): string => rules.get(id)?.name ?? id ?? 'Правило недоступно';
    const candidate = (id: string | null, field: string): JSX.Element => {
        const rule = rules.get(id);
        const target = rule?.targets.find((item) => item.field === field);

        return <>{ruleLabel(id)}{rule && <> · версия {rule.revision}</>}{target && <> → {target.label ?? target.id}</>}</>;
    };
    const orderLabel = (winner: string | null, other: string): string => {
        const first = rules.get(winner);
        const second = rules.get(other);
        if (!first || !second) return '';
        if (first.priority !== second.priority) return ' · ниже приоритет';
        if (first.specificity !== second.specificity) return ' · ниже специфичность';
        return ' · одинаковый ранг и цель';
    };

    return (
        <>
            {preview.message && <p className="alert alert-warning">{preview.status === 'found' && 'Статья пропущена. '}{preview.message}</p>}
            {preview.pair_issue && <p className="alert alert-warning">{preview.pair_issue.label}</p>}
            {card && (
                <section className="mb-3 text-break">
                    <h3>Карточная операция</h3>
                    <div>{cardKinds[card.kind]}{card.merchant && <> · {card.merchant}</>}</div>
                    {(card.mcc || card.terminal_id) && (
                        <div className="text-secondary">
                            {[card.mcc && 'MCC ' + card.mcc, card.terminal_id && 'Терминал ' + card.terminal_id].filter(Boolean).join(' · ')}
                        </div>
                    )}
                    {card.counterparty_label && <div>Контрагент · {card.counterparty_label}</div>}
                    {card.recognition === 'ambiguous' && <p className="text-warning mb-1">Несколько действующих привязок названия продавца.</p>}
                    {card.merchant && <a href={'/cash-transaction-auto-rules/merchant-aliases?transaction=' + encodeURIComponent(transactionId)}>Привязки названия</a>}
                </section>
            )}
            {preview.changes.length === 0 && (
                <p className={preview.status === 'conflict' ? 'text-danger' : 'text-secondary'}>
                    {preview.status === 'none' ? 'Подходящих правил для автоматического применения нет.' : 'Изменений к применению нет.'}
                </p>
            )}
            {preview.changes.length > 0 && (
                <section className="mb-3">
                    <h3>План изменений</h3>
                    <ul className="list-unstyled mb-0">
                        {preview.changes.map((change) => (
                            <li key={change.field} className="mb-2 text-break">
                                <strong>{change.label}</strong> · {change.from} → {change.to}
                                <div className="text-secondary">{ruleLabel(change.rule_id)} · версия {change.revision}</div>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            {preview.fields.length > 0 && (
                <details className="mb-3">
                    <summary>Как выбраны правила</summary>
                    {preview.fields.map((field) => (
                        <section key={field.field} className="mt-2 text-break">
                            <h4 className="mb-1">{field.label}</h4>
                            {field.reason && <div>{field.reason}</div>}
                            <div>Текущее значение · {field.from}</div>
                            {field.rule_id !== null && <div>Победитель · {candidate(field.rule_id, field.field)}</div>}
                            {field.other_rule_ids.map((id) => (
                                <div key={id} className="text-secondary">{candidate(id, field.field)}{orderLabel(field.rule_id, id)}</div>
                            ))}
                            {field.conflicting_rule_ids.map((id) => <div key={id}>Конфликт · {candidate(id, field.field)}</div>)}
                        </section>
                    ))}
                    {preview.matching_rules.map((rule) => (
                        <section key={rule.id ?? rule.name} className="mt-2">
                            <h4 className="mb-1 text-break">{rule.name} · версия {rule.revision}</h4>
                            <RuleDetails rule={rule} />
                        </section>
                    ))}
                </details>
            )}
            <details open={assignment !== null && preview.changes.length === 0}>
                <summary>Почему назначена статья?</summary>
                {assignment === null ? (
                    <p className="mb-0 mt-2 text-secondary">В истории нет сведений о назначении текущей статьи.</p>
                ) : (
                    <div className="mt-2 text-break">
                        <div>{sources[assignment.source]}{when && ' · ' + when.toLocaleString('ru-RU')}</div>
                        {assignment.actor_label && <div>{assignment.actor_label}</div>}
                        {assignment.rule_id && (
                            <div>{assignment.definition?.name ?? assignment.rule_id}{assignment.revision !== null && ' · версия ' + String(assignment.revision)}</div>
                        )}
                        {assignment.definition && <RuleDetails rule={assignment.definition} />}
                        {assignment.source === 'rule' && !assignment.definition && <div className="text-secondary">Условия этой версии не сохранились.</div>}
                    </div>
                )}
            </details>
        </>
    );
}
