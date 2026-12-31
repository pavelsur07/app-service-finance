import { currencySymbol } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { formatChange } from '../common/money';
import { TotalsBar } from '../common/TotalsBar';
import type { Report } from './report.types';
import type { ReportSection } from './reportTree';
import { ROUTES } from './reportUrl';
import { hasSyncProblems, syncProblems } from './syncText';

export interface ReportSummaryProps {
    report: Report;
    sections: readonly ReportSection[];
}

/** Полоса над таблицей: состояние автопроведения, итоги сторон, равенство и неучтённые черновики. */
export function ReportSummary({ report, sections }: ReportSummaryProps): JSX.Element {
    const { digits, compare, drafts, sync } = report;
    const problems = sync !== null && hasSyncProblems(sync);

    return (
        <>
            {sync !== null && problems && (
                <div className="vf-br-sync" role="status">
                    <i className="ti ti-alert-triangle" aria-hidden="true" />
                    <div><b>Баланс может быть неполным.</b> {syncProblems(sync)}</div>
                    <a href={ROUTES.sync(report.date)}>Посмотреть проблемы</a>
                </div>
            )}
            <TotalsBar
                sides={sections.map(({ name, now, was }) => ({ name, amount: now, note: compare !== null && was !== null ? `${formatChange(now - was, digits)} с ${formatDateRu(compare.date)}` : null }))}
                difference={BigInt(report.difference)}
                digits={digits}
                symbol={currencySymbol(report.currency ?? '')}
                drafts={drafts}
                date={report.date}
            >
                {sync !== null && !problems && <a className="vf-br-syncok" href={ROUTES.sync(report.date)}>{sync.connected ? `Проводки обработаны, проверено в ${sync.checked}` : 'Автопроведение не подключено'}</a>}
            </TotalsBar>
            {compare !== null && !compare.started && (
                <div className="vf-br-hint"><i className="ti ti-info-circle" aria-hidden="true" /><span>{`На ${formatDateRu(compare.date)} учёт ещё не начат — сравнить не с чем.`}</span></div>
            )}
        </>
    );
}
