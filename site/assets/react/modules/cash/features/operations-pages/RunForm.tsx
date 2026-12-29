import { useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError } from '@/api/client';
import { errorText } from '@/react/shared/ui/Notice';
import { createRun } from './operationsPages.api';
import type { AutoRuleRunFilter } from './operationsPages.api';
import type { Option } from './types';

interface ChoicesProps {
    legend: string;
    hint: string;
    options: readonly Option[];
    selected: readonly string[];
    onChange: (ids: string[]) => void;
}

function Choices({ legend, hint, options, selected, onChange }: ChoicesProps): JSX.Element {
    return (
        <fieldset className="col-md-6">
            <legend className="form-label">{legend}</legend>
            <div className="vf-ops-pop__list border rounded">
                {options.length === 0 && <div className="vf-ops-pop__empty">Выбирать не из чего</div>}
                {options.map((option) => (
                    <label key={option.id} className="dropdown-item">
                        <input
                            className="form-check-input m-0"
                            type="checkbox"
                            checked={selected.includes(option.id)}
                            onChange={(e) => onChange(e.target.checked ? [...selected, option.id] : selected.filter((id) => id !== option.id))}
                        />
                        {option.name}
                    </label>
                ))}
            </div>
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
    // Счёт или правило из прежней выборки могли удалить или отключить.
    const [filter, setFilter] = useState<AutoRuleRunFilter>(() => ({
        ...initial,
        accounts: initial.accounts.filter((id) => accounts.some((option) => option.id === id)),
        rules: initial.rules.filter((id) => rules.some((option) => option.id === id)),
    }));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const patch = (change: Partial<AutoRuleRunFilter>): void => setFilter((current) => ({ ...current, ...change }));
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        setBusy(true);
        setError(null);
        createRun(filter, csrfToken).then(({ id }) => onCreated(id), (e: unknown) => {
            setBusy(false);
            const fields = e instanceof ApiError ? Object.values(e.fields ?? {}) : [];
            setError(fields.length > 0 ? fields.join(' ') : errorText(e));
        });
    };

    return (
        <form className="card-body" onSubmit={submit} data-rule-run-preview>
            <div className="row g-3">
                <div className="col-sm-6">
                    <label className="form-label" htmlFor="rule-run-from">С даты</label>
                    <input id="rule-run-from" className="form-control" type="date" value={filter.from} required onChange={(e) => patch({ from: e.target.value })} />
                </div>
                <div className="col-sm-6">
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
                <div className="col-12">
                    <label className="form-label" htmlFor="rule-run-mode">Режим</label>
                    <select id="rule-run-mode" className="form-select" value={filter.mode} onChange={(e) => patch({ mode: e.target.value === 'safe' ? 'safe' : 'replace_auto_assigned' })}>
                        <option value="safe">Заполнить пустые и системные значения</option>
                        <option value="replace_auto_assigned">Заменить автоматические назначения</option>
                    </select>
                    <div className="form-hint">Режим замены включает назначения правил и ИИ. Подтверждённые финансистом статьи защищены.</div>
                </div>
                {error !== null && <div className="col-12"><div className="alert alert-danger mb-0" role="alert">{error}</div></div>}
                <div className="col-12">
                    <button type="submit" className="btn btn-primary" disabled={busy}>{busy ? 'Рассчитываю…' : 'Рассчитать'}</button>
                </div>
            </div>
        </form>
    );
}
