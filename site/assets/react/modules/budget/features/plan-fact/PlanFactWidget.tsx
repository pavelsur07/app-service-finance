import { useMemo, useState } from 'react';
import { BudgetTabs } from '../../shared/BudgetTabs';
import { yearUrl } from '../../shared/budget-routes';
import { visibleRows } from '../budget-grid/grid-logic';
import { PlanFactTable } from './PlanFactTable';
import { PlanFactToolbar } from './PlanFactToolbar';
import { totalLabel } from './plan-fact';
import type { PlanFactPageProps } from './plan-fact.types';

export function PlanFactWidget(data: PlanFactPageProps): JSX.Element {
    const [collapsed, setCollapsed] = useState<ReadonlySet<string>>(new Set());
    const [summary, setSummary] = useState((data.ytd?.months.length ?? 0) > 0);
    const rows = useMemo(() => visibleRows(data.view?.rows ?? [], collapsed), [data.view, collapsed]);
    const toggle = (id: string): void =>
        setCollapsed((state) => {
            const next = new Set(state);
            if (!next.delete(id)) next.add(id);
            return next;
        });
    const hasTotal = (data.ytd?.months.length ?? 0) > 0;
    return (
        <>
            <div className="vf-ops-head">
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
            <div className="card vf-card mb-4">
                <BudgetTabs year={data.year} active="plan-fact" />
                <PlanFactToolbar data={data} />
                {data.version === null || data.view === null ? (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">На {data.year} год вариантов нет</div>
                        <div className="vf-ops-empty__hint">Создайте вариант бюджета.</div>
                        <a className="btn btn-primary" href={yearUrl(data.year)}>
                            Варианты
                        </a>
                    </div>
                ) : (
                    <>
                        {!data.hasApproved && (
                            <div className="alert alert-info m-3">
                                Утвердите вариант или выберите черновик: утверждённого варианта на {data.year} год нет,
                                показан «{data.version.name}».
                            </div>
                        )}
                        {data.view.warnings.map((warning, index) => (
                            <div key={index} className="alert alert-warning m-3 mb-0">
                                {warning}
                            </div>
                        ))}
                        {hasTotal && (
                            <div className="budget-mobile-period-toggle px-3 pb-2 d-print-none">
                                <button
                                    type="button"
                                    className="btn btn-sm"
                                    aria-pressed={!summary}
                                    onClick={() => setSummary((value) => !value)}
                                >
                                    {summary ? 'Показать периоды' : 'Показать итоги'}
                                </button>
                            </div>
                        )}
                        {rows.length === 0 ? (
                            <div className="vf-ops-empty">
                                <div className="vf-ops-empty__title">Нет статей для сравнения</div>
                            </div>
                        ) : (
                            <PlanFactTable data={data} rows={rows} summary={summary} onToggle={toggle} />
                        )}
                        <div className="card-footer small text-secondary vf-pf-legend">
                            <div>
                                <span className="vf-pf__mark vf-pf__mark--up" aria-hidden="true">
                                    ▲
                                </span>{' '}
                                лучше плана ·{' '}
                                <span className="vf-pf__mark vf-pf__mark--down" aria-hidden="true">
                                    ▼
                                </span>{' '}
                                хуже плана (для расходов лучше — меньше по модулю). У показателей в процентах отклонение
                                — в п. п.
                            </div>
                            <div>
                                <span className="vf-pf-legend__hl" aria-hidden="true" /> Подсветка: отклонение больше{' '}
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
                    </>
                )}
            </div>
        </>
    );
}
