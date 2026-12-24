import { useMemo, useState } from 'react';
import { BudgetTabs } from '../../shared/BudgetTabs';
import { yearUrl } from '../../shared/budget-routes';
import { ReportToolbar } from '@/react/shared/report/ReportToolbar';
import { useNarrow } from '@/react/shared/report/useReportScreen';
import { visibleRows } from '../budget-grid/grid-logic';
import { PlanFactTable } from './PlanFactTable';
import { PlanFactToolbar } from './PlanFactToolbar';
import { printScope, totalLabel } from './plan-fact';
import type { PlanFactPageProps } from './plan-fact.types';

export function PlanFactWidget(data: PlanFactPageProps): JSX.Element {
    const [collapsed, setCollapsed] = useState<ReadonlySet<string>>(new Set());
    const [summary, setSummary] = useState((data.ytd?.months.length ?? 0) > 0);
    // Телефон на боку: высоты мало, но периоды помещаются.
    const narrow = useNarrow('(max-width: 767px)');
    const [viewport, setViewport] = useState<HTMLDivElement | null>(null);
    const rows = useMemo(() => visibleRows(data.view?.rows ?? [], collapsed), [data.view, collapsed]);
    const groups = useMemo(
        () => visibleRows(data.view?.rows ?? [], new Set()).filter((row) => row.hasChildren).map(({ row }) => row.id),
        [data.view],
    );
    const allExpanded = !groups.some((id) => collapsed.has(id));
    const toggle = (id: string): void =>
        setCollapsed((state) => {
            const next = new Set(state);
            if (!next.delete(id)) next.add(id);
            return next;
        });
    const hasTotal = (data.ytd?.months.length ?? 0) > 0;
    return (
        <>
            <div className="vf-ops-head budget-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Доходы и расходы</li>
                            <li className="breadcrumb-item">
                                <a href={yearUrl(data.year)}>Бюджет ОПиУ</a>
                            </li>
                            <li className="breadcrumb-item active" aria-current="page">
                                План–факт
                            </li>
                        </ol>
                    </nav>
                    <h1>План–факт {data.year}</h1>
                    <p className="vf-ops-head__lead">
                        Где факт разошёлся с планом и насколько. Отклонение = факт − план в знаке отчёта ОПиУ: минус —
                        хуже для прибыли.
                    </p>
                </div>
            </div>
            <div className="card vf-card budget-tabs d-print-none">
                <BudgetTabs year={data.year} active="plan-fact" />
            </div>
            {data.version === null || data.view === null ? (
                <div className="card vf-card">
                    <div className="vf-card-bar"><PlanFactToolbar data={data} /></div>
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">На {data.year} год вариантов нет</div>
                        <div className="vf-ops-empty__hint">Создайте вариант бюджета.</div>
                        <a className="btn btn-primary" href={yearUrl(data.year)}>
                            Варианты
                        </a>
                    </div>
                </div>
            ) : (
                <>
                    <div className="d-none d-print-block mb-2">{printScope(data)}</div>
                    {viewport !== null && (
                        <ReportToolbar
                            viewport={viewport}
                            title="Фильтры план–факта"
                            filtered={data.filterQuery.projects !== undefined || data.filterQuery.centers !== undefined}
                            canExpand={groups.length > 0}
                            allExpanded={allExpanded}
                            toggleAll={() => setCollapsed(new Set(allExpanded ? groups : []))}
                        >
                            <PlanFactToolbar data={data} />
                        </ReportToolbar>
                    )}
                    <div className="budget-sheet">
                        {!data.hasApproved && (
                            <div className="alert alert-info mb-2">
                                Утвердите вариант или выберите черновик: утверждённого варианта на {data.year} год нет,
                                показан «{data.version.name}».
                            </div>
                        )}
                        {data.view.warnings.map((warning, index) => (
                            <div key={index} className="alert alert-warning mb-2">
                                {warning}
                            </div>
                        ))}
                        {hasTotal && narrow && (
                            <div className="mb-2 d-print-none">
                                <button type="button" className="btn btn-sm" onClick={() => setSummary((value) => !value)}>
                                    {summary ? 'Показать периоды' : 'Показать итоги'}
                                </button>
                            </div>
                        )}
                        <div ref={setViewport} data-report-scroll role="region" aria-label="Таблица план–факт" tabIndex={0}>
                            {rows.length === 0 ? (
                                <div className="vf-ops-empty">
                                    <div className="vf-ops-empty__title">Нет статей для сравнения</div>
                                </div>
                            ) : (
                                <PlanFactTable data={data} rows={rows} brief={summary && narrow && hasTotal} onToggle={toggle} />
                            )}
                        </div>
                    <div className="small text-secondary budget-legend">
                        <div>
                            <span className="budget-mark" aria-hidden="true">
                                ▲
                            </span>{' '}
                            лучше плана ·{' '}
                            <span className="budget-mark" aria-hidden="true">
                                ▼
                            </span>{' '}
                            хуже плана (для расходов лучше — меньше по модулю). У показателей в процентах отклонение
                            — в п. п.
                        </div>
                        <div>
                            <span className="budget-legend__highlight" aria-hidden="true" /> Подсветка: отклонение больше{' '}
                            {data.view.thresholdPercent}% от плана или факт без плана.
                        </div>
                        <div>
                            {hasTotal
                                ? `${totalLabel(data.ytd?.months ?? [])} — по закрытым месяцам.`
                                : `За ${data.year} год закрытых месяцев нет — итог не считается.`}{' '}
                            Текущий месяц не сравнивается; будущие месяцы: факт пустой, отклонение не считается.
                            {!data.reportLinkable &&
                                ' ЦФО «Общий» включает операции без ЦФО, а отчёт ОПиУ при фильтре по ЦФО их не показывает, поэтому ссылок на отчёт нет.'}
                        </div>
                    </div>
                    </div>
                </>
            )}
        </>
    );
}
