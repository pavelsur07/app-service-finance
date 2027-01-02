import { ReferenceField } from '@/react/shared/reference-picker';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError } from '@/api/client';
import { errorText } from '@/react/shared/ui/Notice';
import { createRun } from './operationsPages.api';
import type { AutoRuleRunFilter } from './operationsPages.api';
import { restoreSelection } from './runSelection';
import type { Option } from './types';
import { useActive } from './useActive';

interface ChoicesProps {
    legend: string;
    hint: string;
    options: readonly Option[];
    selected: readonly string[];
    onChange: (ids: string[]) => void;
}

function Choices({ legend, hint, options, selected, onChange }: ChoicesProps): JSX.Element {
    return (
        <fieldset>
            <legend className="form-label">{legend}</legend>
            <ReferenceField items={options} selectedIds={selected} onApply={onChange} placeholder={legend} />
            <div className="form-hint mt-1">{hint}</div>
        </fieldset>
    );
}

export interface RunFormProps {
    initial: AutoRuleRunFilter;
    accounts: readonly Option[];
    rules: readonly Option[];
    csrfToken: string;
    onCreated: (runId: string) => void;
}

/** Выборка пересчёта: «Рассчитать» сохраняет предпросмотр и открывает его. */
export function RunForm({ initial, accounts, rules, csrfToken, onCreated }: RunFormProps): JSX.Element {
    const [restored] = useState(() => restoreSelection(initial, accounts, rules));
    const [filter, setFilter] = useState<AutoRuleRunFilter>(restored.filter);
    const [widen, setWiden] = useState(false);
    const needsWiden = restored.widened.some((key) => filter[key].length === 0);
    const active = useActive();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const patch = (change: Partial<AutoRuleRunFilter>): void => setFilter((current) => ({ ...current, ...change }));
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (busy || (needsWiden && !widen)) return;
        setBusy(true);
        setError(null);
        createRun(filter, csrfToken).then(({ id }) => active() && onCreated(id), (e: unknown) => {
            setBusy(false);
            const fields = e instanceof ApiError ? Object.values(e.fields ?? {}) : [];
            setError(fields.length > 0 ? fields.join(' ') : errorText(e));
        });
    };

    return (
        <form className="card-body" onSubmit={submit} data-rule-run-preview>
            <div className="vf-reference-grid">
                {restored.lost.length > 0 && (
                    <div className="vf-reference-wide">
                        <div className="alert alert-warning mb-0" role="status">
                            Из прежней выборки больше недоступны: {restored.lost.join(', ')}. Проверьте выбор.
                        </div>
                    </div>
                )}
                <div>
                    <label className="form-label" htmlFor="rule-run-from">С даты</label>
                    <input id="rule-run-from" className="form-control" type="date" value={filter.from} required onChange={(e) => patch({ from: e.target.value })} />
                </div>
                <div>
                    <label className="form-label" htmlFor="rule-run-to">По дату включительно</label>
                    <input id="rule-run-to" className="form-control" type="date" value={filter.to} required onChange={(e) => patch({ to: e.target.value })} />
                </div>
                <Choices legend="Счета" hint="Пустой выбор включает все счета." options={accounts} selected={filter.accounts} onChange={(ids) => patch({ accounts: ids })} />
                <Choices
                    legend="Правила"
                    hint="Победители определяются среди всех активных правил. При выборе применяются только выбранные победители."
                    options={rules}
                    selected={filter.rules}
                    onChange={(ids) => patch({ rules: ids })}
                />
                <fieldset className="vf-reference-wide">
                    <legend className="form-label">Что менять</legend>
                    <div className="vf-cx-pick">
                        {([
                            ['safe', 'Заполнить пустые и системные значения', 'Сохранить существующие назначения.'],
                            ['replace_auto_assigned', 'Заменить автоматические назначения', 'Режим замены включает назначения правил и ИИ.'],
                        ] as const).map(([mode, label, hint]) => (
                            <button type="button" className={filter.mode === mode ? 'active' : ''} key={mode}
                                aria-pressed={filter.mode === mode} onClick={() => patch({ mode })}>
                                <i className={filter.mode === mode ? 'ti ti-circle-dot' : 'ti ti-circle'} aria-hidden />
                                <span><strong>{label}</strong><span className="vf-cx-s d-block">{hint}</span></span>
                            </button>
                        ))}
                    </div>
                    <div className="form-hint">Подтверждённые финансистом статьи защищены.</div>
                </fieldset>
                {needsWiden && (
                    <div className="vf-reference-wide">
                        <label className="form-check mb-0">
                            <input type="checkbox" className="form-check-input" checked={widen} required onChange={(e) => setWiden(e.target.checked)} />
                            <span className="form-check-label">Выбранное раньше недоступно — рассчитать по всем {restored.widened.filter((key) => filter[key].length === 0).map((key) => key === 'accounts' ? 'счетам' : 'правилам').join(' и ')}.</span>
                        </label>
                    </div>
                )}
                {error !== null && <div className="vf-reference-wide"><div className="alert alert-danger mb-0" role="alert">{error}</div></div>}
                <div className="vf-reference-wide">
                    <button type="submit" className="btn btn-primary" disabled={busy || (needsWiden && !widen)}>{busy ? 'Рассчитываю…' : 'Рассчитать'}</button>
                </div>
            </div>
        </form>
    );
}
