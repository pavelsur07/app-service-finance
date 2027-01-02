import '@/styles/components/balance-totals.css';
import '@/styles/components/category-tree.css';
import '@/styles/components/docform.css';
import '@/styles/components/list-bar.css';
import '@/styles/components/segment-tabs.css';
import '../common/balance-screens.css';
import './cash.css';
import { useMemo, useState } from 'react';
import { createPortal } from 'react-dom';
import { currencySymbol } from '@/react/shared/format/amount';
import { useLeaveGuard } from '@/react/shared/lib/useLeaveGuard';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { LoadState } from '@/react/shared/ui/LoadState';
import { errorText, NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { AccrualsTab } from './AccrualsTab';
import { AutomationControl } from './AutomationControl';
import { cashApi, isConflict, PAGES, reviewUrl } from './cash.api';
import type { AssignRequest, CashAccount, CashGroup, CashTab, CashUrl, CashView, Reconciliation, Scope } from './cash.types';
import { readUrl, toSearch } from './cashUrl';
import { OperationCard } from './OperationCard';
import { ReconcileTab } from './ReconcileTab';
import type { Choice } from './reviewModel';
import { assignedText, number, operationsText } from './reviewModel';
import { ReviewTab } from './ReviewTab';
import type { RuleEdits } from './rulesModel';
import { RulesTab } from './RulesTab';

export interface CashPageProps {
    csrfToken: string;
    today: string;
    startDate: string;
    currency: string;
    digits: number;
    initialized: boolean;
}

export interface CashWidgetProps extends CashPageProps {
    slots: { state: HTMLElement | null; notice: HTMLElement | null };
}

/** Отмена действия: пока настройки не изменил никто другой. */
interface Undo {
    revision: number;
    run: () => Promise<unknown>;
    done: string;
}

const PAGE = 50;
const TABS: readonly (readonly [CashTab, string])[] = [['todo', 'Разбор'], ['rules', 'Правила'], ['accruals', 'Начисления'], ['rec', 'Сверка']];
const CONFLICT = 'Настройки или операции изменились. Данные обновлены, ваш выбор сохранён — проверьте его и повторите.';

/** Экран «Проводки ДДС»: вкладка и отбор — в адресе, правки правил живут при переходе между вкладками. */
export function CashWidget({ slots, csrfToken, today, startDate, currency, digits, initialized }: CashWidgetProps): JSX.Element {
    const { state: url, navigate } = useUrlState<CashUrl>(readUrl, toSearch);
    const api = useMemo(() => cashApi(csrfToken), [csrfToken]);
    const money = useMemo(() => ({ digits, symbol: currencySymbol(currency) }), [digits, currency]);
    const [limit, setLimit] = useState(PAGE);
    const resource = useResource<CashView>(reviewUrl(limit));
    const view = resource.data;
    const state = view?.state ?? null;
    const [notice, setNotice] = useState<(Notice & { undo?: Undo }) | null>(null);
    const [choices, setChoices] = useState<Readonly<Record<string, Choice>>>({});
    const [edits, setEdits] = useState<RuleEdits>({});
    const [accrualEdits, setAccrualEdits] = useState<RuleEdits>({});
    const [saving, setSaving] = useState<string | null>(null);
    useLeaveGuard(Object.keys(edits).length + Object.keys(accrualEdits).length > 0);

    const go = (next: Partial<CashUrl>): void => navigate({ ...url, ...next });
    const open = (tab: CashTab): void => {
        setNotice(null);
        go({ tab, source: '' });
    };
    const done = (text: string, undo?: Undo): void => {
        setNotice(text === '' ? null : { variant: 'success', text, undo });
        resource.reload();
    };
    const failed = (error: unknown): void => {
        const conflict = isConflict(error);
        setNotice({ variant: conflict ? 'warning' : 'danger', text: conflict ? CONFLICT : errorText(error) });
        if (conflict) {
            resource.reload();
        }
    };
    const assign = async (request: Omit<AssignRequest, 'revision'>, account: CashAccount | null): Promise<boolean> => {
        if (state === null) {
            return false;
        }
        setNotice(null);
        try {
            const result = await api.assign({ ...request, revision: state.revision });
            const undo = { revision: result.revision, run: () => api.assign({ ...request, accountId: null, revision: result.revision }), done: 'Назначение отменено.' };
            done(account === null ? 'Назначение убрано.' : assignedText(account.name, result), result.undoable ? undo : undefined);

            return true;
        } catch (error) {
            failed(error);

            return false;
        }
    };
    const assignGroup = (group: CashGroup, account: CashAccount, scope: Scope, sourceIds: string[]): void => {
        setSaving(group.id);
        void assign({ scope, inflow: group.inflow, categoryId: group.categoryId, partyId: group.partyId, sourceIds, accountId: account.id }, account).then((ok) => {
            setSaving(null);
            if (ok) {
                setChoices(({ [group.id]: _, ...rest }) => rest);
            }
        });
    };
    const automation = async (enabled: boolean): Promise<void> => {
        if (state === null) {
            return;
        }
        try {
            await api.automation(state.revision, enabled);
        } catch (error) {
            if (isConflict(error)) {
                resource.reload();
            }
            throw error;
        }
        done(enabled ? 'Автопроведение включено.' : 'Автопроведение остановлено. Проведённые документы не изменились.');
    };
    const transfer = async (report: Reconciliation): Promise<void> => {
        try {
            const { queued } = await api.transfer(report.date, report.digest);
            done(`Передано на проведение: ${operationsText(queued)}. Через несколько минут сверьте ещё раз.`);
        } catch (error) {
            if (!isConflict(error)) {
                throw error;
            }
            setNotice({ variant: 'warning', text: 'Данные изменились. Сверка пересчитана — проверьте её и передайте ещё раз.' });
            resource.reload();
        }
    };
    const undo = notice?.undo;
    const canUndo = undo !== undefined && state !== null && state.revision <= undo.revision;
    const runUndo = (action: Undo): void => {
        setNotice(null);
        action.run().then(() => done(action.done), failed);
    };

    return (
        <>
            {slots.state !== null && view !== null && createPortal(<AutomationControl view={view} disabled={resource.loading} onSwitch={automation} />, slots.state)}
            {slots.notice !== null && createPortal(
                <NoticeBar notice={notice} onClose={() => setNotice(null)}>
                    {canUndo && <button type="button" className="btn btn-link vf-ops-undo" onClick={() => runUndo(undo)}>Отменить</button>}
                </NoticeBar>, slots.notice)}
            <div className="vf-bk-sub">
                <div className="vf-seg vf-dl-tabs" role="group" aria-label="Проводки ДДС">
                    {TABS.map(([tab, label]) => (
                        <button key={tab} type="button" className={tab === url.tab ? 'active' : undefined} aria-pressed={tab === url.tab} onClick={() => open(tab)}>
                            {label}{tab === 'todo' && view !== null && <span className="vf-dl-n">{number(view.operations)}</span>}
                        </button>
                    ))}
                </div>
                {url.tab === 'todo' && view !== null && view.operations > 0 && <span className="vf-cat-total vf-bk-hide">{operationsText(view.operations)} без счёта, похожие собраны вместе</span>}
            </div>
            {url.tab === 'todo' && (
                <LoadState resource={resource} inCard resetHref={PAGES.cash} notFound={{ href: PAGES.cash, label: 'Обновить страницу' }} skeleton={<TableSkeleton label="Загружаю операции без счёта" columns={['Платежи', `Сумма, ${money.symbol}`, 'Счёт баланса', 'Для чего действует']} />}>
                    {(data) => (
                        <>
                            {url.source !== '' && <OperationCard key={url.source} id={url.source} accounts={data.accounts.filter(({ use }) => use === 'counter')} rules={data.rules} groups={data.groups} money={money} onAssign={assign} onClose={() => go({ source: '' })} />}
                            <ReviewTab
                                onReload={resource.reload}
                                view={data}
                                money={money}
                                choices={choices}
                                saving={saving}
                                onChoice={(group, choice) => setChoices((current) => ({ ...current, [group.id]: choice }))}
                                onAssign={assignGroup}
                                onMore={() => setLimit(limit + PAGE)}
                                onRules={() => go({ tab: 'rules', source: '', filter: 'none', search: '' })}
                                onReconcile={() => open('rec')}
                            />
                        </>
                    )}
                </LoadState>
            )}
            {url.tab === 'rules' && (
                <RulesTab api={api} state={state} money={money} filter={url.filter} search={url.search} edits={edits} onEdits={setEdits} onFilter={go} onSaved={done} onFailed={failed} onStop={() => automation(false)} />
            )}
            {url.tab === 'accruals' && (
                <AccrualsTab api={api} state={state} money={money} date={url.through === '' ? today : url.through} today={today} filter={url.filter} search={url.search} edits={accrualEdits} onEdits={setAccrualEdits} onNavigate={go} onTemplate={() => go({ tab: 'rules', source: '', filter: 'all', search: '' })} onSaved={done} onFailed={failed} />
            )}
            {url.tab === 'rec' && (initialized ? (
                <ReconcileTab date={url.through === '' ? today : url.through} today={today} startDate={startDate} state={state} money={money} onDate={(through) => go({ through: through === today ? '' : through })} onReview={() => open('todo')} onTransfer={transfer} />
            ) : (
                <div className="vf-br-start">
                    <h2>Начальные остатки не проведены</h2>
                    <p>Сверять остатки можно после того, как введены начальные остатки на дату начала учёта.</p>
                    <a className="btn btn-primary" href={PAGES.opening}>Ввести начальные остатки</a>
                </div>
            ))}
        </>
    );
}
