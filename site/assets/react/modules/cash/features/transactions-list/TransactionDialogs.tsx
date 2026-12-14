import { Fragment, useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { ApiError } from '@/api/client';
import { Modal } from '@/react/shared/ui/Modal';
import { useDialog } from '@/react/shared/ui/useDialog';
import { AmountFields } from './FilterBar';
import type { Filters } from './filters';
import type { CashApi } from './transactions.api';
import type { AutoRuleApplyResult, AutoRulePreview } from './transactions.types';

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
export function AutoRuleDialog({ transactionId, api, onChanged, onClose }: AutoRuleDialogProps): JSX.Element {
    const [state, setState] = useState<AutoRuleState>({ step: 'loading' });
    const [checks, setChecks] = useState(0);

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
        if (!preview.confirmation) return;
        setState({ step: 'preview', preview, applying: true });
        api.applyAutoRule(transactionId, ruleId, preview.confirmation).then(
            (result) => {
                setState({ step: 'applied', result });
                if (result.ok && result.changed) {
                    onChanged();
                }
            },
            (e: unknown) => setState({ step: 'apply-failed', text: message(e, 'Не удалось обработать запрос. Попробуйте ещё раз.') }),
        );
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
                    <button type="button" className="btn btn-primary" onClick={() => {
                        setState({ step: 'loading' });
                        setChecks((value) => value + 1);
                    }} data-autofocus>Проверить заново</button>
                    {closeButton}
                </>
            );
        }
    } else {
        const { preview } = state;
        body = <AutoRulePreviewBody preview={preview} />;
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

    return <Modal title="Автоправило" onClose={onClose} busy={busy} scrollable footer={footer}>{body}</Modal>;
}

interface AutoRulePreviewBodyProps {
    preview: AutoRulePreview;
}

function AutoRulePreviewBody({ preview }: AutoRulePreviewBodyProps): JSX.Element {
    const pairIssue = preview.pair_issue !== null && (
        <div className="alert alert-warning">
            <div className="fw-bold">{preview.pair_issue.title}</div>
            <div>{preview.pair_issue.label}</div>
        </div>
    );

    switch (preview.status) {
        case 'skipped':
            return <div className="alert alert-warning mb-0">{preview.message}</div>;
        case 'found':
            return (
                <>
                    {preview.message && <div className="alert alert-warning">Статья пропущена. {preview.message}</div>}
                    {preview.conflicts.length > 0 && (
                        <div className="alert alert-warning">
                            <div className="fw-bold">Конфликтующие поля будут пропущены</div>
                            <ul className="mb-0 mt-2">
                                {preview.conflicts.map((c) => <li key={c.field}>{c.field}: {c.rules.join(', ')}</li>)}
                            </ul>
                        </div>
                    )}
                    {pairIssue}
                    <div className="mb-2">
                        <div className="h3">Найдено автоправило</div>
                        <div className="text-secondary">«{preview.rule?.name}» (безопасное заполнение, {preview.rule?.operation_type})</div>
                    </div>
                    {preview.changes.length > 0 && (
                        <div className="mb-3">
                            {preview.changes.map((c) => <div key={c.label}><strong>{c.label}:</strong> {c.from} → {c.to}</div>)}
                        </div>
                    )}
                </>
            );
        case 'conflict':
            return (
                <>
                    {pairIssue}
                    <div className="alert alert-danger mb-0">
                        <div className="fw-bold">Все найденные поля конфликтуют и не будут изменены</div>
                        <ul className="mb-0 mt-2">
                            {preview.conflicting_rules.map((r) => <li key={r.name}>{r.name} — приоритет {r.priority}</li>)}
                        </ul>
                    </div>
                </>
            );
        default:
            return <div className="h3 mb-0">Подходящих автоправил не найдено</div>;
    }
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
