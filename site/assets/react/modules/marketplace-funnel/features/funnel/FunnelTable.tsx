import { formatDecimal } from '@/react/shared/format/amount';
import { Amount } from '@/react/shared/ui/Amount';
import { SortLink } from '@/react/shared/ui/SortLink';
import { ariaSort, nextSort } from '@/react/shared/ui/sort';
import type { FunnelLabels, FunnelReport, FunnelStages } from './funnel.types';
import { STAGES } from './stages';
import type { Stage } from './stages';
import type { FunnelState } from './state';

export interface FunnelTableProps {
    report: FunnelReport;
    state: FunnelState;
    channelLabels: FunnelLabels['channelLabels'];
    onChange: (patch: Partial<FunnelState>) => void;
    hrefWith: (patch: Partial<FunnelState>) => string;
}

/** Товар × ступени воронки: сортировка в шапке, конверсии под числами, итог по всему отбору. */
export function FunnelTable({ report, state, channelLabels, onChange, hrefWith }: FunnelTableProps): JSX.Element {
    return (
        <table className="table card-table table-vcenter vf-ops-table">
            <thead className="sticky-top">
                <tr>
                    <th scope="col">Товар</th>
                    {STAGES.map((stage) => {
                        const next = nextSort(state, stage.sort);

                        return (
                            // перенос подписи: иначе на 1200 px таблица шире карточки
                            <th key={stage.sort} scope="col" className="text-end text-wrap" aria-sort={ariaSort(state, stage.sort)}>
                                <SortLink active={state.sort === stage.sort} dir={state.dir} href={hrefWith(next)} onSort={() => onChange(next)}>{stage.label}</SortLink>
                            </th>
                        );
                    })}
                </tr>
            </thead>
            <tbody>
                {report.rows.map((row) => (
                    <tr key={`${row.channel}:${row.sku}`}>
                        <td>
                            {report.channels.length > 1 && <span className="badge bg-secondary-lt me-1">{channelLabels[row.channel] ?? row.channel}</span>}
                            <span className="vf-ops-strong">{row.sku}</span>
                            <div className="vf-ops-sub">{row.title ?? row.supplier_sku}</div>
                        </td>
                        {STAGES.map((stage) => {
                            const share = stage.conversion === undefined ? null : row.conversions[stage.conversion];

                            return (
                                <td key={stage.sort} className="text-end text-nowrap">
                                    <StageValue stages={row.stages} stage={stage} />
                                    {/* toFixed(6) — десятичная запись без экспоненты, та же точность, что у Twig `vf_number` */}
                                    {share !== null && <div className="vf-ops-sub">{formatDecimal(share.toFixed(6), 1)} %</div>}
                                </td>
                            );
                        })}
                    </tr>
                ))}
            </tbody>
            {/* не tfoot: отступы колонок стилей .vf-ops-table заданы для thead и tbody */}
            <tbody>
                <tr>
                    <th scope="row">{state.q === '' ? 'Итого' : 'Итого по найденным'}</th>
                    {STAGES.map((stage) => (
                        <td key={stage.sort} className="text-end text-nowrap fw-semibold"><StageValue stages={report.total} stage={stage} /></td>
                    ))}
                </tr>
            </tbody>
        </table>
    );
}

interface StageValueProps {
    stages: FunnelStages;
    stage: Stage;
}

/** Ступень, которой у маркетплейса нет, — «нет данных», не ноль. */
function StageValue({ stages, stage }: StageValueProps): JSX.Element {
    const value = stages[stage.value];
    if (value === null) {
        return <span className="text-secondary fw-normal">нет данных</span>;
    }

    return typeof value === 'string' ? <Amount value={value} /> : <span className="vf-amount">{formatDecimal(String(value), 0)}</span>;
}
