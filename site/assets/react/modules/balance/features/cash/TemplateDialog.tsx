import { useEffect, useRef, useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import type { PresetLine } from './accrualModel';
import { presetGroups } from './accrualModel';
import { STOP_TEXT } from './AutomationControl';
import type { CashApi } from './cash.api';
import { ACCRUALS_URL, isConflict, PAGES } from './cash.api';
import type { AccrualView, CashRule, CashRules, Money, PresetPreview, RuleChange } from './cash.types';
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

const SECTIONS: Record<CashRule['section'], string> = { money: '', in: 'Поступление · ', out: 'Оплата · ' };

/** «Заполнить по шаблону»: выбор, затем предпросмотр без записи. */
export function TemplateDialog({ api, rules, enabled, money, onStop, onReload, onApplied, onClose }: TemplateDialogProps): JSX.Element {
    const accruals = useResource<AccrualView>(ACCRUALS_URL);
    const { reload: reloadAccruals } = accruals;
    // Правила перечитаны: статьи начислений хранятся в тех же настройках и тоже устарели.
    const seen = useRef(rules.revision);
    useEffect(() => {
        if (seen.current !== rules.revision) {
            seen.current = rules.revision;
            reloadAccruals();
        }
    }, [rules.revision, reloadAccruals]);
    const payments = presetRows(rules.rows);
    const rows: PresetLine[] = [
        ...payments.map(({ rule, accountId }) => ({ key: rule.key, accountId, title: SECTIONS[rule.section] + rule.name, hint: rule.hint })),
        ...rules.parties.map(({ key, name, accountId }) => ({ key, accountId, title: `Выплаты площадки · ${name}`, hint: false })),
        ...(accruals.data?.rules ?? []).flatMap(({ key, kind, name, accountId, suggested }) => (accountId === null && suggested !== null ? [{ key, accountId: suggested, title: `${kind === 'source' ? 'Начисления площадки' : 'Начисление'} · ${name}`, hint: false }] : [])),
    ];
    // Предложенное шаблоном отмечено сразу, совпадения по названию — нет; храним только отличия от этого.
    const offered = new Set(payments.filter(({ rule }) => rule.suggested === null).map(({ rule }) => rule.key));
    const [toggled, setToggled] = useState<ReadonlySet<string>>(new Set());
    const isPicked = (key: string): boolean => offered.has(key) === toggled.has(key);
    const [allowed, setAllowed] = useState(false);
    const [preview, setPreview] = useState<PresetPreview | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const chosen = rows.filter(({ key }) => isPicked(key));
    const changes = chosen.map(({ key, accountId }): RuleChange => ({ key, accountId }));
    const names = new Map([...rules.accounts, ...(accruals.data?.accounts ?? [])].map(({ id, name }) => [id, name]));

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
                reloadAccruals();
            }
        } finally {
            setBusy(false);
        }
    };
    const check = (): Promise<void> => run(async () => {
        setAllowed(false);
        setPreview(await api.previewPreset(rules.revision, changes));
    });
    const apply = ({ digest, negative }: PresetPreview): Promise<void> => run(async () => onApplied(changes.length, (await api.applyPreset(rules.revision, changes, digest, allowed ? negative.map(({ id }) => id) : [])).revision));
    const toggle = (key: string): void => setToggled((current) => {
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
                        ? <button type="button" className="btn btn-primary" disabled={busy || enabled || accruals.loading || chosen.length === 0} onClick={() => void check()}>{busy ? 'Считаю…' : 'Проверить'}</button>
                        : <button type="button" className="btn btn-primary" disabled={busy || enabled} onClick={() => void apply(preview)}>{busy ? 'Добавляю…' : `Добавить правила: ${number(chosen.length)}`}</button>}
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
            {accruals.error !== null && preview === null && <div className="alert alert-warning" role="alert">Начисления ОПиУ не загрузились: {accruals.error} <button type="button" className="btn btn-sm" onClick={accruals.reload}>Повторить</button></div>}
            {preview !== null ? <Preview preview={preview} money={money} allowed={allowed} onAllowed={setAllowed} /> : accruals.loading && accruals.data === null ? <div role="status">Загружаю шаблон…</div> : rows.length === 0 ? 'Новых предложений нет: у остальных статей подходят несколько счетов, их выбирают вручную.' : (
                <>
                    Добавим счета там, где шаблон знает один подходящий вариант. Оплата и начисление одной статьи идут на один счёт: начисление создаёт долг, оплата его закрывает. Существующие правила не изменятся. Профиль: {rules.profile}.
                    <div className="vf-bk-tpl">
                        {presetGroups(rows).map((group) => group.map(({ key, accountId, title, hint }) => (
                            <label key={key}>
                                <input type="checkbox" className="form-check-input" checked={isPicked(key)} onChange={() => toggle(key)} />
                                <span>{title}<span className="vf-bk-s d-block">{names.get(accountId)}{hint && ' · совпадение по названию, проверьте смысл'}</span></span>
                            </label>
                        )))}
                    </div>
                </>
            )}
        </Modal>
    );
}

function Preview({ preview, money, allowed, onAllowed }: { preview: PresetPreview; money: Money; allowed: boolean; onAllowed: (allowed: boolean) => void }): JSX.Element {
    return (
        <>
            {preview.negative.length > 0 && (
                <div className="alert alert-warning d-block">
                    <b>Разрешить минус счетам расчётов?</b>
                    <div>{preview.negative.map(({ name }) => name).join(', ')}</div>
                    <div>Минус появляется, когда оплата проведена раньше начисления. Без разрешения такие документы остановятся на разборе.</div>
                    <label className="form-check mt-2 mb-0">
                        <input type="checkbox" className="form-check-input" checked={allowed} onChange={(event) => onAllowed(event.target.checked)} />
                        <span className="form-check-label">Разрешить отрицательный остаток</span>
                    </label>
                </div>
            )}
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
