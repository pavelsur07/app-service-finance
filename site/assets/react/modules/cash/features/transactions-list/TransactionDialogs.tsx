import { Fragment, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ApiError } from '@/api/client';
import { Modal } from '@/react/shared/ui/Modal';
import { useDialog } from '@/react/shared/ui/useDialog';
import { AutoRuleExplanation } from './AutoRuleExplanation';
import { TransactionCategorySuggestions } from './TransactionCategorySuggestions';
import { AmountFields } from './FilterBar';
import type { Filters } from './filters';
import type { CashApi } from './transactions.api';
import type { AutoRuleApplyResult, AutoRulePreview, AutoRuleSuggestion, AutoRuleSuggestionDecisionResult, Notice, TransactionRow } from './transactions.types';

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
    aiSuggestion: TransactionRow['ai_suggestion'];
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
export function AutoRuleDialog({ transactionId, aiSuggestion, canWrite, api, onChanged, onClose }: AutoRuleDialogProps): JSX.Element {
    const [state, setState] = useState<AutoRuleState>({ step: 'loading' });
    const [checks, setChecks] = useState(0);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [hideAi, setHideAi] = useState(false);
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
        fromAi = false,
    ): void => {
        if (requestInFlight.current) return;
        requestInFlight.current = true;
        setNotice(null);
        setState({ step: 'preview', preview, applying: true });
        request().then(({ outcome, message: detail }) => {
            if (fromAi || outcome === 'accepted') setHideAi(true);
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
        if (!aiSuggestion) return;
        decide(preview, () => accept
            ? api.acceptSuggestion(aiSuggestion.id)
            : api.dismissSuggestion(aiSuggestion.id).then(() => ({ outcome: 'dismissed' })), true);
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
                    ai={hideAi ? null : aiSuggestion}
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

export interface MoreFiltersPanelProps {
    filters: Filters;
    currencies: readonly string[];
    onApply: (patch: Filters) => void;
    onClose: () => void;
}

/** «Ещё фильтры» — offcanvas справа: сумма и валюта (остальное — в строке фильтров). */
export function MoreFiltersPanel({ filters, currencies, onApply, onClose }: MoreFiltersPanelProps): JSX.Element {
    const ref = useDialog(onClose);
    const [from, setFrom] = useState(filters.amountMin ?? '');
    const [to, setTo] = useState(filters.amountMax ?? '');
    const [currency, setCurrency] = useState(filters.currency ?? '');

    return createPortal(
        <>
            <div ref={ref} className="offcanvas offcanvas-end vf-ops-filters show" tabIndex={-1} role="dialog" aria-modal="true" aria-labelledby="transaction-filters-offcanvas-label">
                <div className="offcanvas-header">
                    <h2 className="offcanvas-title" id="transaction-filters-offcanvas-label">Ещё фильтры</h2>
                    <button type="button" className="btn-close" aria-label="Закрыть" onClick={onClose} />
                </div>
                <div className="offcanvas-body">
                    <form
                        className="d-flex flex-column h-100"
                        onSubmit={(event) => {
                            event.preventDefault();
                            onApply({ amountMin: from.trim(), amountMax: to.trim(), currency });
                        }}
                    >
                        <div className="vf-ops-filters__scroll">
                            <p className="vf-ops-filters__lead">Период, счёт, статья, контрагент и направление — в панели над таблицей. Здесь только то, что нужно реже.</p>
                            <section className="vf-ops-filters__section" aria-labelledby="filter-section-amount">
                                <div className="vf-ops-label" id="filter-section-amount">Сумма</div>
                                <AmountFields from={from} to={to} onFrom={setFrom} onTo={setTo} idPrefix="filter-amount" />
                            </section>
                            <section className="vf-ops-filters__section" aria-labelledby="filter-section-currency">
                                <div className="vf-ops-label" id="filter-section-currency">Валюта операции</div>
                                <div className="vf-ops-choice" role="radiogroup" aria-labelledby="filter-section-currency">
                                    {['', ...currencies].map((c) => (
                                        <Fragment key={c || 'all'}>
                                            <input type="radio" className="btn-check" name="currency" id={`filter-currency-${c.toLowerCase() || 'all'}`} value={c} checked={currency === c} onChange={() => setCurrency(c)} />
                                            <label htmlFor={`filter-currency-${c.toLowerCase() || 'all'}`}>{c || 'Все'}</label>
                                        </Fragment>
                                    ))}
                                </div>
                                <div className="vf-ops-filters__hint">Суммы показываются в валюте операции, без пересчёта.</div>
                            </section>
                        </div>
                        <div className="vf-ops-filters__footer">
                            <button type="button" className="btn" onClick={() => onApply({ amountMin: '', amountMax: '', currency: '' })}>Сбросить</button>
                            <button type="submit" className="btn btn-primary">Применить</button>
                        </div>
                    </form>
                </div>
            </div>
            <div className="offcanvas-backdrop fade show" onClick={onClose} />
        </>,
        document.body,
    );
}
