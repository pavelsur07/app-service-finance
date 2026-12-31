import { useEffect, useRef, useState } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { pluralRu } from '@/react/shared/format/plural';
import { cn } from '@/react/shared/lib/cn';
import { useResource } from '@/react/shared/lib/useResource';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { LoadState } from '@/react/shared/ui/LoadState';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { previousMonthEnd } from '../common/dates';
import { DatePill } from '../common/DatePill';
import { formatChange, formatMinor } from '../common/money';
import { PAGES, reconciliationUrl } from './cash.api';
import type { CashState, Money, ReconciledAccount, Reconciliation } from './cash.types';
import { CopyText } from './CopyText';
import { differs, splitAccounts, transferBlock } from './reconcileModel';
import { amountText, number, operationsText } from './reviewModel';

export interface ReconcileTabProps {
    date: string;
    today: string;
    startDate: string;
    /** null — состояние ещё грузится. */
    state: CashState | null;
    money: Money;
    onDate: (date: string) => void;
    onReview: () => void;
    /** Передача; ошибка с причиной — в окне, 409 обрабатывает вызывающий. */
    onTransfer: (report: Reconciliation) => Promise<void>;
}

/** Вкладка «Сверка»: расчёт без записи и передача прошлых операций. */
export function ReconcileTab({ date, today, startDate, state, money, onDate, onReview, onTransfer }: ReconcileTabProps): JSX.Element {
    const resource = useResource<Reconciliation>(reconciliationUrl(date));
    const { reload } = resource;
    // Настройки изменили на этой странице: контрольная сумма устарела.
    const revision = state?.revision;
    const seen = useRef(revision);
    useEffect(() => {
        if (seen.current !== undefined && revision !== seen.current) {
            reload();
        }
        seen.current = revision;
    }, [revision, reload]);

    return (
        <>
            <div className="vf-br-bar">
                <DatePill
                    label={`На ${formatDateRu(date)}`}
                    active
                    icon="ti-calendar"
                    dialogLabel="Дата сверки"
                    options={[{ label: 'Сегодня', date: today }, { label: 'Конец прошлого месяца', date: previousMonthEnd(today) }, { label: 'Начало учёта', date: startDate }]}
                    selected={date}
                    min={startDate}
                    max={today}
                    maxHint={`Дата от ${formatDateRu(startDate)} до сегодня.`}
                    onPick={(picked) => onDate(picked ?? today)}
                />
                <button type="button" className="btn" disabled={resource.loading} onClick={reload}><i className="ti ti-refresh me-1" aria-hidden="true" />Сверить ещё раз</button>
            </div>
            <LoadState resource={resource} inCard resetHref={`${PAGES.cash}?tab=rec`} resetLabel="Сверить на сегодня" notFound={{ href: PAGES.cash, label: 'Обновить страницу' }} skeleton={<TableSkeleton label="Считаю сверку" columns={['Денежный счёт', 'В ДДС', 'В балансе', 'Разница']} rows={4} />}>
                {(report) => <Report report={report} state={state} money={money} onReview={onReview} onTransfer={onTransfer} onDone={reload} />}
            </LoadState>
        </>
    );
}

type ReportProps = Pick<ReconcileTabProps, 'state' | 'money' | 'onReview' | 'onTransfer'> & { report: Reconciliation; onDone: () => void };

function Report({ report, state, money, onReview, onTransfer, onDone }: ReportProps): JSX.Element {
    const [same, setSame] = useState(false);
    const [asking, setAsking] = useState(false);
    const [bad, good] = splitAccounts(report);
    const blocked = transferBlock(report, state);

    return (
        <>
            <div className={cn('vf-ac-eq', !report.matched && 'is-bad')}>
                <dl>
                    <div><dt>Счета с разницей</dt><dd>{number(report.accounts.filter(differs).length)}</dd></div>
                    <div><dt>Операции без счёта</dt><dd>{number(report.unassigned)}{report.unassigned > 0 && <> <button type="button" className="btn btn-link p-0" onClick={onReview}>Разобрать</button></>}</dd></div>
                    <div><dt>Операции с ошибкой</dt><dd>{number(report.failed)}{report.failed > 0 && <> <a className="fw-normal" href={`${PAGES.sync}?date=${report.date}`}>К синхронизации</a></>}</dd></div>
                    {report.processing > 0 && <div><dt>В обработке</dt><dd>{number(report.processing)}</dd></div>}
                </dl>
                <div className="vf-ac-eq__st" role="status"><span><i className={`ti ${report.matched ? 'ti-circle-check' : 'ti-alert-triangle'}`} aria-hidden="true" />{report.matched ? 'Остатки и проводки сверены' : 'Есть расхождения'}</span></div>
            </div>
            {!report.openingOk && <div className="vf-bk-warn">Остатки на начало учёта не совпадают, поэтому передача закрыта. Сначала свяжите счета и сверьте остатки на начало первого дня, до его движений.</div>}
            {report.manual && <div className="vf-bk-warn">На денежных счетах есть ручные движения. Передача остановлена, чтобы не учесть деньги дважды.</div>}
            {report.exchanges.map((exchange) => (
                <div key={exchange.id} className="vf-bk-warn">{formatDateRu(exchange.date)} · Обмен валют или перевод через границу учёта. Проведите вручную {amountText(exchange.amount, money)} с основанием <code>{exchange.reference}</code> <CopyText text={exchange.reference} /></div>
            ))}
            <table className="table card-table table-vcenter vf-bk-table is-plain">
                <thead><tr><th>Денежный счёт</th><th className="vf-bk-c-sum">В ДДС, {money.symbol}</th><th className="vf-bk-c-sum">В балансе, {money.symbol}</th><th className="vf-bk-c-sum">Разница, {money.symbol}</th></tr></thead>
                <tbody>{[...bad, ...(same || bad.length === 0 ? good : [])].map((row, index) => <AccountRow key={`${row.name}-${index}`} row={row} money={money} />)}</tbody>
            </table>
            {bad.length > 0 && good.length > 0 && (
                <button type="button" className="vf-bk-same" aria-expanded={same} onClick={() => setSame(!same)}>
                    <i className={cn('ti ti-chevron-right vf-cat-chev me-1', same && 'is-open')} aria-hidden="true" />{number(good.length)} {pluralRu(good.length, ['счёт сходится', 'счёта сходятся', 'счетов сходятся'])}
                </button>
            )}
            {report.outside > 0 && <div className="vf-bk-li vf-bk-s">Вне валюты или периода счёта: {number(report.outside)}</div>}
            {report.issues.length > 0 && (
                <details className="vf-bk-issues"><summary>Операции, которые требуют внимания: {report.issues.length < report.missing ? `первые ${number(report.issues.length)} из ${number(report.missing)}` : number(report.missing)}</summary>
                    <ul>{report.issues.map((issue) => <li key={issue.id}><a href={`${PAGES.cash}?source=${encodeURIComponent(issue.id)}`}>{formatDateRu(issue.text.slice(0, 10))}{issue.text.slice(10)}</a></li>)}</ul>
                </details>
            )}
            {report.ready > 0 && (
                <div className="vf-bk-pass">
                    <div>
                        <div className="vf-bk-t">{operationsText(report.ready)} {pluralRu(report.ready, ['готова', 'готовы', 'готовы'])} к проведению</div>
                        <div className="vf-bk-s">Прошлые операции, у которых уже есть счёт. Если документ был проведён по старому правилу, он будет сторнирован и создан заново.</div>
                        {report.batch < report.ready && <div className="vf-bk-s">За один раз передаются первые {number(report.batch)}.</div>}
                        {blocked !== null && <div className="vf-bk-s"><b>{blocked}</b></div>}
                    </div>
                    {blocked === null && state !== null && <button type="button" className="btn btn-primary" onClick={() => setAsking(true)}>Передать на проведение</button>}
                </div>
            )}
            {asking && (
                <ConfirmDialog
                    title="Передать на проведение?"
                    text={`Сервис проведёт: ${operationsText(report.batch)}.${report.replace > 0 ? ` Из них уже проведено по старому правилу: ${number(report.replace)} — прежний документ будет сторнирован, вместо него появится новый.` : ''}`}
                    confirmLabel="Передать"
                    busyLabel="Передаю…"
                    confirmClass="btn-primary"
                    onConfirm={() => onTransfer(report).then(onDone)}
                    onClose={() => setAsking(false)}
                />
            )}
        </>
    );
}

function AccountRow({ row, money }: { row: ReconciledAccount; money: Money }): JSX.Element {
    const text = (minor: string | null, none: string): string => (minor === null ? none : formatMinor(BigInt(minor), money.digits));
    const shifted = row.opening !== row.initial && (row.initial !== null || row.opening === null);

    return (
        <tr>
            <td><div>
                <div>{row.name}</div>
                {shifted && <div className="vf-bk-s is-bad">На начало: в ДДС {text(row.opening, 'нет счёта')}, в балансе {text(row.initial, 'нет связи')}</div>}
                {row.reference !== null && row.entry !== null && row.opened !== null && (
                    <div className="vf-bk-s">{row.entered ? 'Введён' : 'Введите'} начальный остаток {amountText(row.entry, money)} на {formatDateRu(row.opened)} с основанием «{row.reference}» <CopyText text={row.reference} /></div>
                )}
            </div></td>
            <td className="vf-bk-c-sum"><span className="vf-bk-m">В ДДС</span>{text(row.expected, 'нет в ДДС')}</td>
            <td className="vf-bk-c-sum"><span className="vf-bk-m">В балансе</span>{text(row.actual, 'нет связи')}</td>
            <td className={cn('vf-bk-c-sum', differs(row) && 'vf-bk-diff')}><span className="vf-bk-m">Разница</span>{row.difference === null ? '—' : formatChange(BigInt(row.difference), money.digits)}</td>
        </tr>
    );
}
