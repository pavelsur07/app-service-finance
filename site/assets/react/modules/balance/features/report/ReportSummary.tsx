import { currencySymbol } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { cn } from '@/react/shared/lib/cn';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { abs, formatChange, formatMinor, withSymbol } from '../common/money';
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
    const symbol = currencySymbol(report.currency ?? '');
    const money = (minor: bigint): string => withSymbol(formatMinor(minor, digits), symbol);
    // Равенство решает серверная разница, а не показанные суммы.
    const difference = BigInt(report.difference);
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
            <div className={cn('vf-ac-eq', difference !== 0n && 'is-bad')}>
                <dl>
                    {sections.map(({ side, name, now, was }) => (
                        <div key={side}>
                            <dt>{name}</dt>
                            <dd>{money(now)}{compare !== null && was !== null && <small>{`${formatChange(now - was, digits)} с ${formatDateRu(compare.date)}`}</small>}</dd>
                        </div>
                    ))}
                    {difference !== 0n && <div className="is-diff"><dt>Расхождение</dt><dd>{money(abs(difference))}</dd></div>}
                </dl>
                <div className="vf-ac-eq__st">
                    <span role="status">
                        <i className={`ti ${difference === 0n ? 'ti-circle-check' : 'ti-alert-triangle'}`} aria-hidden="true" />
                        {difference === 0n ? 'Актив и пассив равны' : difference > 0n ? 'Актив больше пассива' : 'Пассив больше актива'}
                    </span>
                    {drafts > 0 && <a href={ROUTES.drafts(report.date)}>{`${drafts} ${pluralRu(drafts, ['черновик не учтён', 'черновика не учтены', 'черновиков не учтены'])}`}</a>}
                    {sync !== null && !problems && <a className="vf-br-syncok" href={ROUTES.sync(report.date)}>{sync.connected ? `Проводки обработаны, проверено в ${sync.checked}` : 'Автопроведение не подключено'}</a>}
                </div>
            </div>
            {compare !== null && !compare.started && (
                <div className="vf-br-hint"><i className="ti ti-info-circle" aria-hidden="true" /><span>{`На ${formatDateRu(compare.date)} учёт ещё не начат — сравнить не с чем.`}</span></div>
            )}
        </>
    );
}
