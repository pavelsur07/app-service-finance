import { useEffect, useRef, useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { LoadState } from '@/react/shared/ui/LoadState';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { previousMonthEnd } from '../common/dates';
import { DatePill } from '../common/DatePill';
import type { CashApi } from './cash.api';
import { accrualTransferUrl, isConflict, PAGES } from './cash.api';
import type { AccrualTransfer, Money } from './cash.types';
import { manualEffect, transferStatus } from './accrualModel';
import { amountText, number } from './reviewModel';

export interface AccrualTransferSectionProps {
    api: CashApi;
    date: string;
    today: string;
    /** Дата, с которой начисляются документы. */
    start: string;
    revision: number;
    /** Проведение включил текущий пользователь. */
    mine: boolean;
    money: Money;
    onDate: (date: string) => void;
    onSaved: (text: string) => void;
}

/** Сверка документов ОПиУ с проводками и передача прошлых документов. */
export function AccrualTransferSection({ api, date, today, start, revision, mine, money, onDate, onSaved }: AccrualTransferSectionProps): JSX.Element {
    const resource = useResource<AccrualTransfer>(accrualTransferUrl(date));
    const { reload } = resource;
    const [asking, setAsking] = useState(false);
    // Правила изменились: контрольная сумма устарела.
    const seen = useRef(revision);
    useEffect(() => {
        if (seen.current !== revision) {
            seen.current = revision;
            reload();
        }
    }, [revision, reload]);

    const transfer = async (report: AccrualTransfer): Promise<void> => {
        try {
            const { queued } = await api.transferAccruals(report.date, report.digest);
            onSaved(`Передано документов на проведение: ${number(queued)}. Через несколько минут сверьте ещё раз.`);
        } catch (error) {
            if (isConflict(error)) {
                reload();
            }
            throw error;
        }
        reload();
    };

    return (
        <>
            <div className="vf-br-bar">
                <DatePill
                    label={`Документы по ${formatDateRu(date)}`}
                    active
                    icon="ti-calendar"
                    dialogLabel="Дата сверки начислений"
                    options={[{ label: 'Сегодня', date: today }, { label: 'Конец прошлого месяца', date: previousMonthEnd(today) }]}
                    selected={date}
                    min={start}
                    max={today}
                    maxHint={`Дата от ${formatDateRu(start)} до сегодня.`}
                    onPick={(picked) => onDate(picked === null || picked === today ? '' : picked)}
                />
                <button type="button" className="btn" disabled={resource.loading} onClick={reload}><i className="ti ti-refresh me-1" aria-hidden="true" />Сверить ещё раз</button>
            </div>
            <LoadState resource={resource} inCard resetHref={`${PAGES.cash}?tab=accruals`} resetLabel="Сверить на сегодня" notFound={{ href: PAGES.cash, label: 'Обновить страницу' }} skeleton={<TableSkeleton label="Сверяю документы ОПиУ" columns={['Документы', 'Состояние']} rows={2} />}>
                {(report) => (
                    <>
                        <div className="vf-bk-pass">
                            <div>
                                <div className="vf-bk-t" role="status">{transferStatus(report)}</div>
                                {report.cost !== '0' && <div className="vf-bk-s is-bad">Себестоимость {amountText(report.cost, money)} за период не начислена.</div>}
                                {report.ready > 0 && <div className="vf-bk-s">Готово к проведению: {number(report.ready)}{report.ready < report.missing && '. Остальные ждут разбора или следующей передачи'}.</div>}
                                {report.ready > 0 && !mine && <div className="vf-bk-s"><b>Передать документы может тот, кто включил автопроведение.</b></div>}
                            </div>
                            {report.ready > 0 && mine && <button type="button" className="btn btn-primary" disabled={resource.loading} onClick={() => setAsking(true)}>Передать на проведение</button>}
                        </div>
                        {report.manualProfit > 0 && <div className="vf-bk-warn">С начала начислений прибыль меняли вручную, документов: {number(report.manualProfit)}. Проверьте, что доходы и расходы не учтены дважды.</div>}
                        {report.manual > 0 && (
                            <div className="vf-bk-warn">
                                Документов, которые сервис не проводит: {number(report.manual)}.{manualEffect(amountText(report.manualAmount, money), report.manual, report.manualPartial)} Проведите их в Балансе вручную. Месяц можно закрыть и без них, но прибыль тогда будет неполной.
                                <details className="vf-bk-issues"><summary>{report.manualIssues.length < report.manual ? `Первые ${number(report.manualIssues.length)}` : 'Показать документы'}</summary>
                                    <ul>{report.manualIssues.map((issue) => <li key={issue.id}><a href={PAGES.profitDocument(issue.id)}>{formatDateRu(issue.text.slice(0, 10))}{issue.text.slice(10)}</a></li>)}</ul>
                                </details>
                            </div>
                        )}
                        {report.issues.length > 0 && (
                            <details className="vf-bk-issues"><summary>Документы, которые требуют внимания: {report.issues.length < report.missing ? `первые ${number(report.issues.length)} из ${number(report.missing)}` : number(report.issues.length)}</summary>
                                <ul>{report.issues.map((issue) => <li key={issue.id}><a href={PAGES.profitDocument(issue.id)}>{formatDateRu(issue.text.slice(0, 10))}{issue.text.slice(10)}</a></li>)}</ul>
                            </details>
                        )}
                        {asking && (
                            <ConfirmDialog
                                title="Передать на проведение?"
                                text={`Сервис проведёт или отменит начисления, документов ОПиУ: ${number(report.ready)}.${report.manualProfit > 0 ? ' За этот период прибыль уже меняли вручную: проверьте, что она не учтётся дважды.' : ''}`}
                                confirmLabel="Передать"
                                busyLabel="Передаю…"
                                confirmClass="btn-primary"
                                onConfirm={() => transfer(report)}
                                onClose={() => setAsking(false)}
                            />
                        )}
                    </>
                )}
            </LoadState>
        </>
    );
}
