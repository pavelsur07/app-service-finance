import { useEffect, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { useResource } from '@/react/shared/lib/useResource';
import { LoadState } from '@/react/shared/ui/LoadState';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import type { CashApi } from './cash.api';
import { PAGES, RULES_URL } from './cash.api';
import type { CashAccount, CashRule, CashRules, CashState, Money, RuleFilter } from './cash.types';
import { ExceptionDialog } from './ExceptionDialog';
import { number } from './reviewModel';
import { RuleRow } from './RuleRow';
import type { RuleEdits } from './rulesModel';
import { changedMeanwhile, countOf, keepEdits, toChanges, visibleRules, withEdit, withoutSaved } from './rulesModel';
import { TemplateDialog } from './TemplateDialog';

export interface RulesTabProps {
    api: CashApi;
    /** null — состояние ещё грузится. */
    state: CashState | null;
    money: Money;
    filter: RuleFilter;
    search: string;
    edits: RuleEdits;
    onEdits: (update: (edits: RuleEdits) => RuleEdits) => void;
    onFilter: (next: { filter?: RuleFilter; search?: string }) => void;
    /** Записано: перечитать состояние; `undo` — отмена шаблона. */
    onSaved: (text: string, undo?: { revision: number; run: () => Promise<unknown>; done: string }) => void;
    onFailed: (error: unknown) => void;
    onStop: () => Promise<void>;
}

const FILTERS: readonly (readonly [RuleFilter, string])[] = [['all', 'Все'], ['none', 'Без счёта'], ['exceptions', 'Исключения']];
const SECTIONS = [['money', 'Денежные счета'], ['in', 'Поступления'], ['out', 'Расходы']] as const;
const UNDONE = 'Последнее применение шаблона отменено. Созданные счета сохранились.';

/** Вкладка «Правила»: все назначения одной таблицей, сохранение — одной кнопкой. */
export function RulesTab(props: RulesTabProps): JSX.Element {
    const { api, state, edits, onEdits, onSaved, onFailed } = props;
    const resource = useResource<CashRules>(RULES_URL);
    const { data, loading, reload } = resource;
    const [errors, setErrors] = useState<Readonly<Record<string, string>>>({});
    const [dialog, setDialog] = useState<CashRule | 'template' | null>(null);
    const [busy, setBusy] = useState(false);

    // Настройки изменили на этой же странице (автопроведение, назначение): версия таблицы устарела.
    useEffect(() => {
        if (state !== null && data !== null && !loading && state.revision > data.revision) {
            reload();
        }
    }, [state, data, loading, reload]);
    const update = useRef(onEdits);
    useEffect(() => {
        update.current = onEdits;
    });
    useEffect(() => {
        if (data !== null) {
            update.current((current) => keepEdits(current, data.rows));
        }
    }, [data]);

    const edit = (rule: CashRule, value: string | null): void => {
        setErrors(({ [rule.key]: _, ...rest }) => rest);
        onEdits((current) => withEdit(current, rule, value));
    };
    const failed = (error: unknown): void => {
        setErrors((error instanceof ApiError ? error.fields : undefined) ?? {});
        onFailed(error);
        if (error instanceof ApiError && error.status === 409) {
            reload();
        }
    };
    const save = (rules: CashRules): void => {
        setBusy(true);
        api.saveRules(rules.revision, toChanges(edits)).then(() => {
            setErrors({});
            onEdits((current) => withoutSaved(current, edits));
            onSaved('Правила сохранены. Операции без счёта будут пересчитаны, проведённые документы не изменились.');
            reload();
        }).catch(failed).finally(() => setBusy(false));
    };
    const undo = (revision: number): void => {
        setBusy(true);
        api.undoPreset(revision).then(() => { onSaved(UNDONE); reload(); }).catch(failed).finally(() => setBusy(false));
    };

    return (
        <LoadState resource={resource} inCard resetHref={`${PAGES.cash}?tab=rules`} notFound={{ href: PAGES.cash, label: 'Обновить страницу' }} skeleton={<TableSkeleton label="Загружаю правила" columns={['Счёт или статья ДДС', 'Счёт баланса', 'Откуда', 'Операций']} />}>
            {(rules) => {
                const dirty = Object.keys(edits).length;
                const clashes = rules.rows.filter((rule) => changedMeanwhile(rule, edits)).length;
                const shown = visibleRules(rules.rows, rules.accounts, edits, props.filter, props.search);

                return (
                    <>
                        <div className="vf-br-bar">
                            <SearchBox key={props.search} value={props.search} placeholder="Статья, контрагент или счёт" ariaLabel="Найти правило" onSubmit={(search) => props.onFilter({ search })} />
                            <div className="vf-seg vf-dl-tabs" role="group" aria-label="Какие правила показать">
                                {FILTERS.map(([id, label]) => (
                                    <button key={id} type="button" className={id === props.filter ? 'active' : undefined} aria-pressed={id === props.filter} onClick={() => props.onFilter({ filter: id })}>
                                        {label}<span className="vf-dl-n">{number(countOf(rules.rows, id, edits))}</span>
                                    </button>
                                ))}
                            </div>
                            <button type="button" className="btn ms-auto" disabled={dirty > 0 || state === null} title={dirty > 0 ? 'Сначала сохраните или отмените изменения' : undefined} onClick={() => setDialog('template')}><i className="ti ti-wand me-1" aria-hidden="true" />Заполнить по шаблону</button>
                        </div>
                        {state?.undo === true && !state.enabled && (
                            <div className="vf-br-hint"><i className="ti ti-info-circle" aria-hidden="true" /><span>Последнее применение шаблона можно отменить до следующего сохранения. <button type="button" className="vf-bk-link" disabled={busy} onClick={() => undo(rules.revision)}>Отменить</button></span></div>
                        )}
                        {shown.length === 0 ? <div className="vf-cat-none">Правила не найдены. <button type="button" className="btn btn-link p-0" onClick={() => props.onFilter({ filter: 'all', search: '' })}>Показать все</button></div> : (
                            <table className="table card-table table-vcenter vf-bk-table is-mid">
                                <thead>
                                    <tr>
                                        <th>Счёт или статья ДДС</th>
                                        <th className="vf-bk-r-acc">Счёт баланса</th>
                                        <th className="vf-bk-r-src">Откуда</th>
                                        <th className="vf-bk-r-n">Операций</th>
                                        <th className="vf-bk-r-act"><span className="visually-hidden">Действия</span></th>
                                    </tr>
                                </thead>
                                {SECTIONS.map(([section, title]) => {
                                    const rows = shown.filter((rule) => rule.section === section);

                                    return rows.length > 0 && (
                                        <tbody key={section}>
                                            <tr className="vf-bk-sec"><td colSpan={5}>{title}</td></tr>
                                            {rows.map((rule) => (
                                                <RuleRow onReload={reload} key={rule.key} rule={rule} rules={rules} edits={edits} error={errors[rule.key]} disabled={busy} onEdit={(value) => edit(rule, value)} onException={() => setDialog(rule)} />
                                            ))}
                                        </tbody>
                                    );
                                })}
                            </table>
                        )}
                        {dirty > 0 && (
                            <div className="vf-bk-save">
                                <div role="status"><b>Изменено правил: {number(dirty)}</b><div className="vf-bk-s">Проведённые документы сами не изменятся: их замену предложит «Сверка».</div>{clashes > 0 && <div className="vf-bk-s is-bad">Пока вы меняли правила, часть из них сохранили с другим счётом: {number(clashes)}. Проверьте отмеченные строки.</div>}</div>
                                <div className="btn-list">
                                    <button type="button" className="btn" disabled={busy} onClick={() => { setErrors({}); onEdits(() => ({})); }}>Отменить</button>
                                    <button type="button" className="btn btn-primary" disabled={busy} onClick={() => save(rules)}>{busy ? 'Сохраняю…' : 'Сохранить'}</button>
                                </div>
                            </div>
                        )}
                        {rules.single > 0 && <div className="vf-bk-li vf-bk-s">Назначено отдельным операциям: {number(rules.single)}. Такой счёт меняют в карточке операции.</div>}
                        <div className="vf-cat-legend"><span><i className="ti ti-info-circle" aria-hidden="true" />Точное важнее общего: счёт одной операции, затем исключение для контрагента, затем правило статьи</span></div>
                        {dialog === 'template' && state !== null && (
                            <TemplateDialog
                                api={api}
                                rules={rules}
                                enabled={state.enabled}
                                money={props.money}
                                onStop={props.onStop}
                                onReload={() => { onSaved(''); reload(); }}
                                onApplied={(count, revision) => {
                                    setDialog(null);
                                    onSaved(`Добавлено правил по шаблону: ${number(count)}. Автопроведение выключено — включите его, когда проверите правила. Начисления ОПиУ включают на вкладке «Начисления».`, { revision, run: () => api.undoPreset(revision), done: UNDONE });
                                    reload();
                                }}
                                onClose={() => setDialog(null)}
                            />
                        )}
                        {dialog !== null && dialog !== 'template' && (
                            <ExceptionDialog
                                rule={dialog}
                                taken={new Set(rules.rows.map(({ key }) => key))}
                                accounts={rules.accounts.filter((account: CashAccount) => account.use === 'counter')}
                                onSave={(key, accountId, party) => api.saveRules(rules.revision, [{ key, accountId }]).then(() => {
                                    onSaved(`Исключение для «${party}» сохранено.`);
                                    reload();
                                })}
                                onReload={() => { onSaved(''); reload(); }}
                                onClose={() => setDialog(null)}
                            />
                        )}
                    </>
                );
            }}
        </LoadState>
    );
}
