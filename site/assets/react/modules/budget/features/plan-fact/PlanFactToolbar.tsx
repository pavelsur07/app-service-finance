import { BUDGET_PLAN_FACT } from '../../shared/budget-routes';
import { PlanFactPicker } from './PlanFactPicker';
import type { PlanFactPageProps } from './plan-fact.types';

interface SegmentProps {
    label: string;
    items: { label: string; href: string; active: boolean }[];
}

function Segment({ label, items }: SegmentProps): JSX.Element {
    return (
        <div className="vf-seg" role="group" aria-label={label}>
            {items.map((item) => (
                <a
                    key={item.label}
                    href={item.href}
                    className={item.active ? 'active' : undefined}
                    aria-current={item.active ? 'true' : undefined}
                >
                    {item.label}
                </a>
            ))}
        </div>
    );
}

interface ToolbarProps {
    data: PlanFactPageProps;
}

export function PlanFactToolbar({ data }: ToolbarProps): JSX.Element {
    const { year, years, version, versions, archived, show, period, layout, filterQuery } = data;
    const href = (changes: {
        version?: string;
        show?: string;
        period?: string;
        layout?: string;
        projects?: string[];
        centers?: string[];
    }): string => {
        const query = new URLSearchParams({
            year: String(year),
            version: changes.version ?? version?.id ?? '',
            show: changes.show ?? show,
            period: changes.period ?? period,
        });
        if (changes.layout !== undefined) query.set('layout', changes.layout);
        for (const id of changes.projects ?? filterQuery.projects ?? []) query.append('projects[]', id);
        for (const id of changes.centers ?? filterQuery.centers ?? []) query.append('centers[]', id);
        return `${BUDGET_PLAN_FACT}?${query}`;
    };
    return (
        <div className="vf-card-bar d-print-none vf-pf-bar">
            <div className="vf-pf-bar__filters">
                <div className="vf-pf-bar__field">
                    <label className="vf-pf-bar__label" htmlFor="pf-year">
                        Год
                    </label>
                    <select
                        id="pf-year"
                        value={year}
                        className="form-select w-auto"
                        onChange={(event) => window.location.assign(`${BUDGET_PLAN_FACT}?year=${event.target.value}`)}
                    >
                        {years.map((y) => (
                            <option key={y} value={y}>
                                {y}
                            </option>
                        ))}
                    </select>
                </div>
                {version !== null && (
                    <>
                        <div className="vf-pf-bar__field">
                            <label className="vf-pf-bar__label" htmlFor="pf-version">
                                Вариант
                            </label>
                            <select
                                id="pf-version"
                                value={version.id}
                                className="form-select w-auto"
                                onChange={(event) => window.location.assign(href({ version: event.target.value }))}
                            >
                                {[...versions, ...archived].map((v) => (
                                    <option key={v.id} value={v.id}>
                                        {v.name} · {v.statusLabel}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {data.projectOptions.length > 1 && (
                            <PlanFactPicker
                                label="Проект"
                                value={data.projectLabel}
                                options={data.projectOptions}
                                project
                                onApply={(projects) => window.location.assign(href({ projects }))}
                            />
                        )}
                        {data.centerOptions.length > 1 && (
                            <PlanFactPicker
                                label="ЦФО"
                                value={data.centerLabel}
                                options={data.centerOptions}
                                onApply={(centers) => window.location.assign(href({ centers }))}
                            />
                        )}
                        <Segment
                            label="Период"
                            items={[
                                { label: 'Месяцы', href: href({ period: 'month' }), active: period === 'month' },
                                { label: 'Кварталы', href: href({ period: 'quarter' }), active: period === 'quarter' },
                            ]}
                        />
                    </>
                )}
            </div>
            {version !== null && (
                <div className="vf-pf-bar__views">
                    {show === 'all' && (
                        <Segment
                            label="Раскладка"
                            items={[
                                { label: 'Колонками', href: href({ layout: 'columns' }), active: layout === 'columns' },
                                { label: 'Строками', href: href({ layout: 'rows' }), active: layout === 'rows' },
                            ]}
                        />
                    )}
                    <Segment
                        label="Показатель"
                        items={[
                            ['all', 'Все показатели'],
                            ['plan', 'План'],
                            ['fact', 'Факт'],
                            ['diff', 'Отклонение'],
                            ['percent', '%'],
                        ].map(([key, label]) => ({ label, href: href({ show: key }), active: show === key }))}
                    />
                </div>
            )}
        </div>
    );
}
