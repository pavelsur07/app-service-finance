import { useEffect, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { Modal } from '@/react/shared/ui/Modal';
import { AutoRuleExplanation } from './AutoRuleExplanation';
import { TransactionCategorySuggestions } from './TransactionCategorySuggestions';

import type { CashApi } from './transactions.api';
import type { AutoRuleApplyResult, AutoRulePreview, AutoRuleSuggestion, AutoRuleSuggestionDecisionResult, Notice } from './transactions.types';

const message = (e: unknown, fallback: string): string => (e instanceof ApiError && e.status !== 0 ? e.message : fallback);

export interface ConfirmDialogProps {
    title: string;
    text: string;
    confirmLabel: string;
    confirmClass: string;
    /** Запрос; ошибка показывается в окне, успех закрывает его. */
    onConfirm: () => Promise<void>;
    onClose: () => void;
    icon?: boolean;
}

/** Подтверждение действия: удаление, удаление выбранных, создание без маппинга. */
export function ConfirmDialog({ title, text, confirmLabel, confirmClass, onConfirm, onClose, icon = false }: ConfirmDialogProps): JSX.Element {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const confirm = (): void => {
        setBusy(true);
        setError(null);
        onConfirm().then(onClose, (e: unknown) => {
            setBusy(false);
            setError(message(e, 'Не удалось выполнить запрос. Попробуйте ещё раз.'));
        });
    };

    return (
        <Modal
            title={<>{icon && <i className="ti ti-alert-triangle text-warning me-2" aria-hidden="true" />}{title}</>}
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="button" className={`btn ${confirmClass}`} disabled={busy} onClick={confirm} data-autofocus>{confirmLabel}</button>
                </>
            }
        >
            <p className="mb-0 text-secondary">{text}</p>
            {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{error}</div>}
        </Modal>
    );
}

export interface AutoRuleDialogProps {
    transactionId: string;
    canWrite: boolean;
    api: CashApi;
    /** Правило применено и что-то поменяло — перечитать список. */
    onChanged: () => void;
    onClose: () => void;
}

type AutoRuleState =
    | { step: 'loading' }
    | { step: 'failed'; text: string }
    | { step: 'preview'; preview: AutoRulePreview; applying: boolean }
    | { step: 'applied'; result: AutoRuleApplyResult }
    | { step: 'apply-failed'; text: string };

/** «Автоправило» одной операции: предпросмотр `CashAutoRulePreviewResponse` и применение. */
export function AutoRuleDialog({ transactionId, canWrite, api, onChanged, onClose }: AutoRuleDialogProps): JSX.Element {
    const [state, setState] = useState<AutoRuleState>({ step: 'loading' });
    const [checks, setChecks] = useState(0);
    const [notice, setNotice] = useState<Notice | null>(null);
    const requestInFlight = useRef(false);

    const recheck = (): void => {
        setState({ step: 'loading' });
        setChecks((value) => value + 1);
    };

    useEffect(() => {
        let alive = true;
        api.autoRulePreview(transactionId).then(
            (preview) => alive && setState({ step: 'preview', preview, applying: false }),
            (e: unknown) => alive && setState({ step: 'failed', text: message(e, 'Ошибка загрузки') }),
        );

        return () => {
            alive = false;
        };
    }, [api, transactionId, checks]);

    const apply = (ruleId: string, preview: AutoRulePreview): void => {
        if (!preview.confirmation || requestInFlight.current) return;
        requestInFlight.current = true;
        setNotice(null);
        setState({ step: 'preview', preview, applying: true });
        api.applyAutoRule(transactionId, ruleId, preview.confirmation).then(
            (result) => {
                setState({ step: 'applied', result });
                if (result.ok && result.changed) {
                    onChanged();
                }
            },
            (e: unknown) => setState({ step: 'apply-failed', text: message(e, 'Не удалось обработать запрос. Попробуйте ещё раз.') }),
        ).finally(() => {
            requestInFlight.current = false;
        });
    };

    const decide = (
        preview: AutoRulePreview,
        request: () => Promise<AutoRuleSuggestionDecisionResult>,
    ): void => {
        if (requestInFlight.current) return;
        requestInFlight.current = true;
        setNotice(null);
        setState({ step: 'preview', preview, applying: true });
        request().then(({ outcome, message: detail }) => {
            setNotice({
                variant: outcome === 'stale' ? 'warning' : 'success',
                text: detail ?? {
                    accepted: 'Статья ДДС назначена.',
                    dismissed: 'Предложение отклонено.',
                    stale: 'Предложение устарело. Операция, правило или статья изменились.',
                }[outcome],
            });
            onChanged();
            recheck();
        }, (e: unknown) => {
            setState({ step: 'preview', preview, applying: false });
            setNotice({ variant: 'danger', text: message(e, 'Не удалось сохранить решение. Попробуйте ещё раз.') });
        }).finally(() => {
            requestInFlight.current = false;
        });
    };

    const decideRule = (preview: AutoRulePreview, suggestion: AutoRuleSuggestion, accept: boolean): void => {
        const confirmation = suggestion.confirmation;
        if (!confirmation) return;
        decide(preview, () => api.decideRuleSuggestion(transactionId, suggestion.rule_id, {
            revision: suggestion.revision, confirmation, accept,
        }));
    };

    const decideAi = (preview: AutoRulePreview, accept: boolean): void => {
        const ai = preview.ai_suggestion;
        if (!ai) return;
        decide(preview, () => accept
            ? api.acceptSuggestion(ai.id)
            : api.dismissSuggestion(ai.id).then(() => ({ outcome: 'dismissed' })));
    };

    const busy = state.step === 'preview' && state.applying;
    const closeButton = <button type="button" className="btn btn-secondary" onClick={onClose} disabled={busy}>Закрыть</button>;

    let body: JSX.Element;
    let footer: JSX.Element = closeButton;
    if (state.step === 'loading') {
        body = <div className="text-secondary" role="status">Загрузка…</div>;
    } else if (state.step === 'failed') {
        body = <div className="text-danger" role="alert">{state.text}</div>;
    } else if (state.step === 'apply-failed') {
        body = <div className="alert alert-warning mb-0" role="alert">{state.text}</div>;
    } else if (state.step === 'applied') {
        const { result } = state;
        body = result.ok ? (
            <>
                <div className="alert alert-success mb-2" role="status">Применено: {result.changed ? 'да' : 'без изменений'}</div>
                {result.message && <div className="alert alert-warning">Статья пропущена. {result.message}</div>}
                <div>Правило: <strong>{result.rule_name ?? ''}</strong></div>
            </>
        ) : (
            <div className="alert alert-warning mb-0" role="status">{result.message ?? 'Не найдено'}</div>
        );
        footer = <button type="button" className={result.ok ? 'btn btn-primary' : 'btn btn-secondary'} onClick={onClose} data-autofocus>Закрыть</button>;
        if (result.stale) {
            footer = (
                <>
                    <button type="button" className="btn btn-primary" onClick={recheck} data-autofocus>Проверить заново</button>
                    {closeButton}
                </>
            );
        }
    } else {
        const { preview } = state;
        body = (
            <>
                <TransactionCategorySuggestions
                    suggestions={preview.suggestions ?? []}
                    ai={preview.ai_suggestion ?? null}
                    canWrite={canWrite}
                    busy={busy}
                    onRuleDecision={(suggestion, accept) => decideRule(preview, suggestion, accept)}
                    onAiDecision={(accept) => decideAi(preview, accept)}
                />
                <AutoRuleExplanation preview={preview} transactionId={transactionId} />
            </>
        );
        const rule = preview.status === 'found' ? preview.rule : null;
        if (rule !== null && preview.confirmation) {
            footer = (
                <>
                    <button type="button" className="btn btn-primary" disabled={busy} onClick={() => apply(rule.id, preview)}>Применить</button>
                    {closeButton}
                </>
            );
        }
    }

    return (
        <Modal title="Автоправило" onClose={onClose} busy={busy} scrollable footer={footer}>
            {notice && <div className={`alert alert-${notice.variant}`} role={notice.variant === 'danger' ? 'alert' : 'status'}>{notice.text}</div>}
            {body}
        </Modal>
    );
}
