import type { AutoRulePreview, AutoRuleSuggestion } from './transactions.types';

interface TransactionCategorySuggestionsProps {
    suggestions: readonly AutoRuleSuggestion[];
    ai: AutoRulePreview['ai_suggestion'];
    busy: boolean;
    canWrite: boolean;
    onRuleDecision: (suggestion: AutoRuleSuggestion, accept: boolean) => void;
    onAiDecision: (accept: boolean) => void;
}

interface DecisionButtonsProps {
    disabled: boolean;
    onDecision: (accept: boolean) => void;
}

function DecisionButtons({ disabled, onDecision }: DecisionButtonsProps): JSX.Element {
    return (
        <div className="d-flex flex-wrap gap-2 mt-2">
            <button type="button" className="btn btn-sm btn-outline-primary" disabled={disabled} onClick={() => onDecision(true)}>Принять</button>
            <button type="button" className="btn btn-sm btn-outline-secondary" disabled={disabled} onClick={() => onDecision(false)}>Отклонить</button>
        </div>
    );
}

export function TransactionCategorySuggestions({ suggestions, ai, busy, canWrite, onRuleDecision, onAiDecision }: TransactionCategorySuggestionsProps): JSX.Element | null {
    if (suggestions.length === 0 && !ai) return null;

    return (
        <section className="mb-3" aria-labelledby="transaction-category-suggestions">
            <h3 id="transaction-category-suggestions">Предложения статьи</h3>
            <ul className="list-group">
                {suggestions.map((suggestion) => (
                    <li key={suggestion.rule_id} className="list-group-item text-break">
                        <strong>{suggestion.category_name}</strong>
                        <div className="text-secondary">Автоправило «{suggestion.rule_name}» · версия {suggestion.revision}</div>
                        {canWrite && suggestion.confirmation && (
                            <DecisionButtons disabled={busy} onDecision={(accept) => onRuleDecision(suggestion, accept)} />
                        )}
                    </li>
                ))}
                {ai && (
                    <li className="list-group-item text-break">
                        <strong>{ai.category_name}</strong>
                        <div className="text-secondary">Подсказка ИИ</div>
                        {canWrite && <DecisionButtons disabled={busy} onDecision={onAiDecision} />}
                    </li>
                )}
            </ul>
        </section>
    );
}
