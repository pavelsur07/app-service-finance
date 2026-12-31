import { useState } from 'react';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import { STOP_TEXT } from './AutomationControl';
import type { CashApi } from './cash.api';
import { isConflict, PAGES } from './cash.api';
import type { CashRules, Money, PresetPreview, RuleChange } from './cash.types';
import { amountText, number } from './reviewModel';
import { presetRows } from './rulesModel';

export interface TemplateDialogProps {
    api: CashApi;
    rules: CashRules;
    enabled: boolean;
    money: Money;
    onStop: () => Promise<void>;
    /** Настройки изменились: перечитать, окно остаётся. */
    onReload: () => void;
    onApplied: (count: number, revision: number) => void;
    onClose: () => void;
}

/** «Заполнить по шаблону»: выбор, затем предпросмотр без записи. */
export function TemplateDialog({ api, rules, enabled, money, onStop, onReload, onApplied, onClose }: TemplateDialogProps): JSX.Element {
    const rows = presetRows(rules.rows);
    const [picked, setPicked] = useState<ReadonlySet<string>>(() => new Set(rows.filter(({ rule }) => rule.suggested !== null).map(({ rule }) => rule.key)));
    const [preview, setPreview] = useState<PresetPreview | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const chosen = rows.filter(({ rule }) => picked.has(rule.key));
    const changes = chosen.map(({ rule: { key }, accountId }): RuleChange => ({ key, accountId }));
    const names = new Map(rules.accounts.map(({ id, name }) => [id, name]));

    const run = async (action: () => Promise<void>): Promise<void> => {
        setBusy(true);
        setError(null);
        try {
            await action();
        } catch (e) {
            // Данные изменились: предпросмотр и версия устарели — к выбору со свежими строками.
            setPreview(null);
            setError(errorText(e));
            if (isConflict(e)) {
                onReload();
            }
        } finally {
            setBusy(false);
        }
    };
    const check = (): Promise<void> => run(async () => setPreview(await api.previewPreset(rules.revision, changes)));
    const apply = (digest: string): Promise<void> => run(async () => onApplied(changes.length, (await api.applyPreset(rules.revision, changes, digest)).revision));
    const toggle = (key: string): void => setPicked((current) => {
        const next = new Set(current);
        if (!next.delete(key)) {
            next.add(key);
        }

        return next;
    });

    return (
        <Modal
            title={preview === null ? 'Заполнить по шаблону' : 'Проверка'}
            onClose={onClose}
            busy={busy}
            scrollable
            size={preview === null ? undefined : 'xl'}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={preview === null ? onClose : () => setPreview(null)}>{preview === null ? 'Отмена' : 'Назад'}</button>
                    {preview === null
                        ? <button type="button" className="btn btn-primary" disabled={busy || enabled || chosen.length === 0} onClick={() => void check()}>{busy ? 'Считаю…' : 'Проверить'}</button>
                        : <button type="button" className="btn btn-primary" disabled={busy || enabled} onClick={() => void apply(preview.digest)}>{busy ? 'Добавляю…' : `Добавить правила: ${number(chosen.length)}`}</button>}
                </>
            }
        >
            {error !== null && <div className="alert alert-danger" role="alert">{error}</div>}
            {enabled && (
                <div className="alert alert-warning d-block">
                    <b>Сначала остановите автопроведение.</b> Так правила можно проверить до того, как по ним пройдут документы. {STOP_TEXT}
                    <button type="button" className="btn btn-sm mt-2 d-block" disabled={busy} onClick={() => void run(onStop)}>Остановить автопроведение</button>
                </div>
            )}
            {preview !== null ? <Preview preview={preview} money={money} /> : rows.length === 0 ? 'Новых предложений нет: у остальных статей подходят несколько счетов, их выбирают вручную.' : (
                <>
                    Добавим счета там, где шаблон знает один подходящий вариант. Существующие правила не изменятся. Профиль: {rules.profile}.
                    <div className="vf-bk-tpl">
                        {rows.map(({ rule, accountId }) => (
                            <label key={rule.key}>
                                <input type="checkbox" className="form-check-input" checked={picked.has(rule.key)} onChange={() => toggle(rule.key)} />
                                <span>{rule.section === 'money' ? '' : rule.section === 'in' ? 'Поступление · ' : 'Расход · '}{rule.name}<span className="vf-bk-s d-block">{names.get(accountId)}{rule.hint && ' · совпадение по названию, проверьте смысл'}</span></span>
                            </label>
                        ))}
                    </div>
                </>
            )}
        </Modal>
    );
}

function Preview({ preview, money }: { preview: PresetPreview; money: Money }): JSX.Element {
    return (
        <>
            <p>Рассчитано операций: {number(preview.ready)}, из них переводов {number(preview.transfers)}. Останется на разборе: {number(preview.missing)}. Уже проведено: {number(preview.posted)}.{preview.outside > 0 && ` Вне валюты или периода счёта: ${number(preview.outside)}.`}</p>
            <p>Поступления {amountText(preview.inflow, money)}, расходы {amountText(preview.outflow, money)}, без переводов. Пока ничего не записано.</p>
            <p className="text-secondary">Это оценка: подходящие непроведённые операции прибавлены к текущим остаткам. Даты, ручные документы и полноту операций проверяет «Сверка».</p>
            {preview.openings.length > 0 && (
                <div className="alert alert-warning d-block">
                    <b>Проверьте начальные остатки</b>
                    {preview.openings.map((row) => <div key={row.name}>{row.name}: в ДДС {amountText(row.cash, money)}, в балансе {row.book === null ? 'нет связи' : amountText(row.book, money)}</div>)}
                </div>
            )}
            {preview.effects.length > 0 && (
                <table className="table table-vcenter vf-bk-table is-plain">
                    <thead><tr><th>Счёт</th><th className="vf-bk-c-sum">Сейчас</th><th className="vf-bk-c-sum">Изменение</th><th className="vf-bk-c-sum">Прогноз</th></tr></thead>
                    <tbody>
                        {preview.effects.map((row) => (
                            <tr key={row.account}>
                                <td><div>{row.account}</div>{row.negative && <div className="vf-bk-s is-bad">Возможен минус</div>}</td>
                                <td className="vf-bk-c-sum"><span className="vf-bk-m">Сейчас</span>{amountText(row.before, money)}</td>
                                <td className="vf-bk-c-sum"><span className="vf-bk-m">Изменение</span>{amountText(row.delta, money)}</td>
                                <td className="vf-bk-c-sum"><span className="vf-bk-m">Прогноз</span>{amountText(row.after, money)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
            {preview.issues.length > 0 && (
                <details className="mt-3"><summary>Останутся на разборе: первые {number(preview.issues.length)}</summary>
                    <ul className="mb-0">{preview.issues.map((issue) => <li key={issue.id}><a href={`${PAGES.cash}?source=${encodeURIComponent(issue.id)}`} target="_blank" rel="noopener">{issue.text}</a></li>)}</ul>
                </details>
            )}
        </>
    );
}
