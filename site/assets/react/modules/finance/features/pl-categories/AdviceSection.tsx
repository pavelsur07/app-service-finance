import { useState } from 'react';
import { ADVICE_STATES, compareImpact, requestAdvice, suggestions, undoSuggestions, withSuggestions } from './assistant';
import type { Advice, AdviceRequest, Impact, Period, Suggestion } from './assistant';
import { valueLabel } from './categoryForm';
import type { CategoryState } from './categoryForm';
import { ROUTES } from './plCategories.api';
import type { FormOptions } from './plCategories.types';
import { useFormRequest } from './useFormRequest';

export interface AdviceSectionProps {
    /** Пусто — новая статья. */
    id: string;
    state: CategoryState;
    options: FormOptions;
    period: Period;
    csrfToken: string;
    /** Подставить поля; `impact` — их проверенный расчёт. */
    onApply: (next: CategoryState, impact: Impact | null) => void;
}

/** «Помощник по статье»: ИИ предлагает поля, пользователь выбирает, проверяет влияние и подставляет. Ничего не сохраняет. */
export function AdviceSection({ id, state, options, period, csrfToken, onApply }: AdviceSectionProps): JSX.Element {
    const [instruction, setInstruction] = useState('');
    const [applied, setApplied] = useState<{ before: CategoryState; after: CategoryState; chosen: readonly Suggestion[] } | null>(null);
    const advice = useFormRequest<Advice>(JSON.stringify([state, period, instruction]));
    const ask = (goal: AdviceRequest['goal']): void => void advice.start((signal) => requestAdvice({ id, goal, title: state.name, instruction }, csrfToken, signal), ADVICE_STATES.failed ?? '');

    return (
        <section className="card-body border-top" aria-label="Помощник по статье">
            <h3>Помощник по статье</h3>
            <label className="form-label">
                Опишите задачу для ИИ
                <textarea className="form-control" rows={2} maxLength={600} placeholder="Например, посчитать долю маркетинга в выручке" value={instruction} onChange={(e) => setInstruction(e.target.value)} />
            </label>
            <p className="text-secondary">Укажите название статьи выше. Для новой статьи описание необязательно. Не вводите персональные данные.</p>
            <div className="btn-list">
                <button type="button" className="btn" disabled={advice.busy} onClick={() => ask(id === '' ? 'create' : 'edit')}>Предложить настройки</button>
                <button type="button" className="btn" disabled={advice.busy || state.type === 'LEAF_INPUT'} onClick={() => ask('formula')}>Составить формулу</button>
                {applied !== null && <button type="button" className="btn" onClick={() => { onApply(undoSuggestions(state, applied.before, applied.chosen), null); setApplied(null); }}>Отменить подстановку</button>}
            </div>
            <div className="mt-2 text-break" role="status">
                {advice.busy && 'Готовим подсказку…'}
                {advice.error}
                {advice.data !== null && <Answer advice={advice.data} />}
                {advice.data === null && !advice.busy && advice.error === null && applied !== null && JSON.stringify(applied.after) === JSON.stringify(state) && 'Поля заполнены. Изменения ещё не сохранены.'}
            </div>
            {advice.data?.state === 'ready' && !advice.data.question && (
                <Choices
                    id={id}
                    items={suggestions(advice.data.fields ?? {}, state, options)}
                    state={state}
                    options={options}
                    period={period}
                    csrfToken={csrfToken}
                    onFill={(chosen, impact) => {
                        const after = withSuggestions(state, chosen);
                        setApplied({ before: state, after, chosen });
                        onApply(after, impact);
                    }}
                />
            )}
        </section>
    );
}

function Answer({ advice }: { advice: Advice }): JSX.Element {
    return (
        <>
            <div>{ADVICE_STATES[advice.state] ?? advice.reason}</div>
            {advice.partial && <div>ИИ получил только первые 150 статей.</div>}
            {advice.similar.map((key) => <a key={key} className="d-block" href={ROUTES.edit(key)} target="_blank" rel="noopener">Похожая статья — {advice.paths[key]}</a>)}
            {advice.question && <div>{advice.question}</div>}
        </>
    );
}

interface ChoicesProps extends Omit<AdviceSectionProps, 'onApply'> {
    items: readonly Suggestion[];
    onFill: (chosen: readonly Suggestion[], impact: Impact) => void;
}

function Choices({ id, items, state, options, period, csrfToken, onFill }: ChoicesProps): JSX.Element {
    const [picked, setPicked] = useState<ReadonlySet<string>>(new Set());
    const chosen = items.filter((item) => picked.has(item.field));
    const body = { id, fields: withSuggestions(state, chosen), ...period };
    const check = useFormRequest<Impact>(JSON.stringify(body));
    const report = check.data;

    if (items.length === 0) {
        return <div>Нет новых полей для подстановки.</div>;
    }
    const toggle = (field: string): void => setPicked((current) => {
        const next = new Set(current);
        if (!next.delete(field)) {
            next.add(field);
        }

        return next;
    });

    return (
        <div data-advice-choices>
            {items.map((item) => (
                <label key={item.field} className="form-check my-1">
                    <input type="checkbox" className="form-check-input" checked={picked.has(item.field)} onChange={() => toggle(item.field)} />
                    <span className="form-check-label text-break">{item.label} — {valueLabel(item.field, state[item.field], options)} → {valueLabel(item.field, item.value, options)}</span>
                </label>
            ))}
            <button type="button" className="btn btn-sm my-2" disabled={chosen.length === 0 || check.busy} onClick={() => void check.start((signal) => compareImpact(body, csrfToken, signal), 'Расчёт недоступен. Повторите проверку.')}>Проверить выбранное</button>
            <div role="status">{check.busy ? 'Проверяем влияние…' : check.error}</div>
            {report !== null && (
                <>
                    <div>{report.period} · Зависимости — {report.depends.join(', ') || 'нет'}</div>
                    {report.rows.map((row, index) => <div key={index}>{row.name} — {row.before} → {row.after} ({row.delta})</div>)}
                    <button type="button" className="btn btn-sm my-2" onClick={() => onFill(chosen, report)}>Заполнить форму</button>
                </>
            )}
        </div>
    );
}
