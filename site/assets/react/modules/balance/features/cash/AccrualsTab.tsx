import { useEffect, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { useResource } from '@/react/shared/lib/useResource';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { LoadState } from '@/react/shared/ui/LoadState';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { monthName } from '../periods/PeriodsView';
import { visibleAccruals } from './accrualModel';
import { AccrualRow } from './AccrualRow';
import { AccrualStartDialog } from './AccrualStartDialog';
import { AccrualTransferSection } from './AccrualTransferSection';
import type { CashApi } from './cash.api';
import { ACCRUALS_URL, PAGES } from './cash.api';
import type { AccrualView, CashState, Money, RuleFilter } from './cash.types';
import { number } from './reviewModel';
import type { RuleEdits } from './rulesModel';
import { changedMeanwhile, keepEdits, toChanges, valueOf, withEdit, withoutSaved } from './rulesModel';

export interface AccrualsTabProps {
    api: CashApi;
    /** null — состояние ещё грузится. */
    state: CashState | null;
    money: Money;
    date: string;
    today: string;
    filter: RuleFilter;
    search: string;
    edits: RuleEdits;
    onEdits: (update: (edits: RuleEdits) => RuleEdits) => void;
    onNavigate: (next: { filter?: RuleFilter; search?: string; through?: string }) => void;
    onTemplate: () => void;
    /** Записано: перечитать состояние страницы. */
    onSaved: (text: string) => void;
    onFailed: (error: unknown) => void;
}

const FILTERS: readonly (readonly [RuleFilter, string])[] = [['all', 'Все'], ['none', 'Без счёта']];
const SECTIONS = [['source', 'Маркетплейсы'], ['category', 'Статьи ОПиУ']] as const;
const STOP_TEXT = 'Новые и изменённые документы ОПиУ перестанут попадать в баланс. Проведённые документы не изменятся. Возобновить можно с прежнего месяца.';

/** Вкладка «Начисления»: включение, правила и передача прошлых документов ОПиУ. */
export function AccrualsTab(props: AccrualsTabProps): JSX.Element {
    const { api, state, edits, onEdits, onSaved, onFailed } = props;
    const resource = useResource<AccrualView>(ACCRUALS_URL);
    const { data, loading, reload } = resource;
    const [errors, setErrors] = useState<Readonly<Record<string, string>>>({});
    const [dialog, setDialog] = useState<'start' | 'stop' | null>(null);
    const [busy, setBusy] = useState(false);

    // Настройки изменили на этой же странице: версия таблицы устарела.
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
            update.current((current) => keepEdits(current, data.rules));
        }
    }, [data]);

    const failed = (error: unknown): void => {
        setErrors((error instanceof ApiError ? error.fields : undefined) ?? {});
        onFailed(error);
        if (error instanceof ApiError && error.status === 409) {
            reload();
        }
    };
    const save = (view: AccrualView): void => {
        setBusy(true);
        api.saveRules(view.revision, toChanges(edits)).then(() => {
            setErrors({});
            onEdits((current) => withoutSaved(current, edits));
            onSaved('Правила начислений сохранены. Проведённые документы не изменились.');
            reload();
        }).catch(failed).finally(() => setBusy(false));
    };
    const switchTo = async (view: AccrualView, from: string | null): Promise<void> => {
        try {
            await api.accruals(view.revision, from);
        } catch (error) {
            if (error instanceof ApiError && error.status === 409) {
                onSaved('');
                reload();
            }
            throw error;
        }
        onSaved(from === null ? 'Начисления остановлены. Проведённые документы не изменились.' : 'Начисления включены. Прошлые документы передайте на проведение ниже.');
        reload();
    };

    return (
        <LoadState resource={resource} inCard resetHref={`${PAGES.cash}?tab=accruals`} notFound={{ href: PAGES.cash, label: 'Обновить страницу' }} skeleton={<TableSkeleton label="Загружаю начисления" columns={['Площадка или статья ОПиУ', 'Счёт расчётов', 'Состояние']} />}>
            {(view) => {
                const dirty = Object.keys(edits).length;
                const clashes = view.rules.filter((rule) => changedMeanwhile(rule, edits)).length;
                const shown = visibleAccruals(view.rules, view.accounts, edits, props.filter, props.search);
                const empty = view.rules.filter((rule) => valueOf(rule, edits) === null).length;

                return (
                    <>
                        <div className="vf-bk-pass">
                            <div>
                                <div className="vf-bk-t">{view.enabled && view.from !== null ? `Начисления включены, месяц начала: ${monthName(view.from).toLowerCase()}` : 'Начисления выключены'}</div>
                                <div className="vf-bk-s">Документ ОПиУ уменьшает или увеличивает прибыль в балансе в своём месяце. Оплата в ДДС закрывает расчёты и прибыль не меняет.</div>
                                {view.blocked !== null && <div className="vf-bk-s"><b>{view.blocked}</b></div>}
                            </div>
                            {view.enabled
                                ? <button type="button" className="btn" disabled={busy || loading} onClick={() => setDialog('stop')}>Остановить</button>
                                : view.blocked === null && <button type="button" className="btn btn-primary" disabled={busy || loading} onClick={() => setDialog('start')}>Включить начисления</button>}
                        </div>
                        <div className="vf-bk-warn">Себестоимость товаров пока не начисляется: прибыль в балансе будет выше, чем в ОПиУ, на её сумму.</div>
                        {view.enabled && <AccrualTransferSection api={api} date={props.date} today={props.today} start={view.from ?? view.bookStart} revision={view.revision} mine={view.mine} money={props.money} onDate={(through) => props.onNavigate({ through })} onSaved={onSaved} />}
                        <div className="vf-br-bar">
                            <SearchBox key={props.search} value={props.search} placeholder="Статья или счёт" ariaLabel="Найти правило начисления" onSubmit={(search) => props.onNavigate({ search })} />
                            <div className="vf-seg vf-dl-tabs" role="group" aria-label="Какие правила показать">
                                {FILTERS.map(([id, label]) => (
                                    <button key={id} type="button" className={(id === 'none') === (props.filter === 'none') ? 'active' : undefined} aria-pressed={(id === 'none') === (props.filter === 'none')} onClick={() => props.onNavigate({ filter: id })}>
                                        {label}<span className="vf-dl-n">{number(id === 'none' ? empty : view.rules.length)}</span>
                                    </button>
                                ))}
                            </div>
                            <button type="button" className="btn ms-auto" onClick={props.onTemplate}><i className="ti ti-wand me-1" aria-hidden="true" />К шаблону правил</button>
                        </div>
                        {view.rules.length === 0 ? <div className="vf-cat-none">Статей для начисления нет.</div> : shown.length === 0 ? <div className="vf-cat-none">Правила не найдены. <button type="button" className="btn btn-link p-0" onClick={() => props.onNavigate({ filter: 'all', search: '' })}>Показать все</button></div> : (
                            <table className="table card-table table-vcenter vf-bk-table is-mid">
                                <thead><tr><th>Площадка или статья ОПиУ</th><th className="vf-bk-r-acc">Счёт расчётов</th><th className="vf-bk-r-src">Состояние</th><th className="vf-bk-r-act"><span className="visually-hidden">Действия</span></th></tr></thead>
                                {SECTIONS.map(([kind, title]) => {
                                    const rows = shown.filter((rule) => rule.kind === kind);

                                    return rows.length > 0 && (
                                        <tbody key={kind}>
                                            <tr className="vf-bk-sec"><td colSpan={4}>{title}</td></tr>
                                            {rows.map((rule) => (
                                                <AccrualRow
                                onReload={reload}
                                                    key={rule.key}
                                                    rule={rule}
                                                    accounts={view.accounts}
                                                    edits={edits}
                                                    error={errors[rule.key]}
                                                    disabled={busy}
                                                    onEdit={(value) => {
                                                        setErrors(({ [rule.key]: _, ...rest }) => rest);
                                                        onEdits((current) => withEdit(current, rule, value));
                                                    }}
                                                />
                                            ))}
                                        </tbody>
                                    );
                                })}
                            </table>
                        )}
                        {dirty > 0 && (
                            <div className="vf-bk-save">
                                <div role="status"><b>Изменено правил: {number(dirty)}</b>{clashes > 0 && <div className="vf-bk-s is-bad">Пока вы меняли правила, часть из них сохранили с другим счётом: {number(clashes)}. Проверьте отмеченные строки.</div>}</div>
                                <div className="btn-list">
                                    <button type="button" className="btn" disabled={busy} onClick={() => { setErrors({}); onEdits(() => ({})); }}>Отменить</button>
                                    <button type="button" className="btn btn-primary" disabled={busy} onClick={() => save(view)}>{busy ? 'Сохраняю…' : 'Сохранить'}</button>
                                </div>
                            </div>
                        )}
                        <div className="vf-cat-legend"><span><i className="ti ti-info-circle" aria-hidden="true" />Если документ ОПиУ создан из оплаты, берётся счёт этой оплаты. Иначе — счёт площадки, затем счёт статьи</span></div>
                        {dialog === 'start' && <AccrualStartDialog view={view} today={props.today} empty={view.rules.filter(({ accountId }) => accountId === null).length} onStart={(month) => switchTo(view, month)} onClose={() => setDialog(null)} />}
                        {dialog === 'stop' && <ConfirmDialog title="Остановить начисления?" text={STOP_TEXT} confirmLabel="Остановить" busyLabel="Останавливаю…" confirmClass="btn-danger" onConfirm={() => switchTo(view, null)} onClose={() => setDialog(null)} />}
                    </>
                );
            }}
        </LoadState>
    );
}
