import type { Choices, Line, Values } from './payroll.types';

interface DecimalProps {
    label: string;
    value: string;
    onChange: (value: string) => void;
}

export function Decimal({label, value, onChange}: DecimalProps): JSX.Element {
    return <input className="form-control text-end" inputMode="decimal" aria-label={label} value={value}
        onChange={event => {
            const next = event.target.value.replace(',', '.').replace(/\s/g, '');
            if (/^\d{0,13}(\.\d{0,2})?$/.test(next)) onChange(next);
        }} />;
}

interface SplitProps {
    label: string;
    projects: Values;
    values: Values;
    change: (values: Values) => void;
}

function Split({label, projects, values, change}: SplitProps): JSX.Element {
    const rows = Object.entries(values);
    const available = Object.keys(projects).find(id => !(id in values));
    return <fieldset className="mb-3">
        <legend className="form-label">{label}</legend>
        {rows.map(([project, value], index) => {
            const replace = (key: string, amount: string): void => {
                const next = rows.slice();
                next[index] = [key, amount];
                change(Object.fromEntries(next));
            };
            return <div key={project} className="row g-2 mb-2">
                <div className="col-7">
                    <select className="form-select" aria-label={'Проект ' + (index + 1)} value={project}
                        onChange={e => replace(e.target.value, value)}>
                        {!projects[project] && <option value="">Выберите проект</option>}
                        {Object.entries(projects).map(([id, name]) =>
                            <option key={id} value={id} disabled={id !== project && id in values}>{name}</option>)}
                    </select>
                </div>
                <div className="col-3"><Decimal label={label + ' ' + (index + 1)} value={value} onChange={v => replace(project, v)} /></div>
                <div className="col-2"><button type="button" className="btn btn-ghost-secondary" disabled={rows.length === 1}
                    aria-label="Убрать проект" onClick={() => change(Object.fromEntries(rows.filter(([id]) => id !== project)))}>×</button></div>
            </div>;
        })}
        {available && <button className="btn btn-link px-0" type="button" onClick={() => change({...values, [available]: ''})}>+ Добавить проект</button>}
    </fieldset>;
}

interface AllocationProps {
    line: Line;
    choices: Choices;
    monthly: boolean;
    update: (patch: Partial<Line>) => void;
}

export function Allocation({line, choices, monthly, update}: AllocationProps): JSX.Element {
    const separate = Object.keys(line.bonuses).length > 0;
    const projects = Object.fromEntries(Object.entries(choices.projects).filter(([id]) => !line.center || choices.pairs[line.center]?.[id]));
    return <>
        <label className="form-label">Статья ОПиУ
            <select className="form-select mt-1" value={line.category} onChange={e => update({category:e.target.value})}>
                <option value="">Выберите расходную статью</option>
                {Object.entries(choices.categories).map(([id, name]) => <option key={id} value={id}>{name}</option>)}
            </select>
        </label>
        <label className="form-label">ЦФО
            <select className="form-select mt-1" value={line.center} onChange={e => update({center:e.target.value})}>
                <option value="">Без ЦФО</option>
                {Object.entries(choices.centers).map(([id, name]) => <option key={id} value={id}>{name}</option>)}
            </select>
        </label>
        <p className="text-secondary">Распределите 100% фикса. Для общих расходов выберите проект «Общий».</p>
        <Split label="Доля фикса, %" projects={projects} values={line.shares} change={shares => update({shares})} />
        {monthly && <>
            <label className="form-check">
                <input type="checkbox" className="form-check-input" checked={separate}
                    onChange={e => update({bonuses:e.target.checked ? {[Object.keys(line.shares)[0]]:line.bonus} : {}})} />
                Распределить премию отдельно
            </label>
            {separate ? <Split label="Премия, ₽" projects={projects} values={line.bonuses} change={bonuses => update({bonuses})} />
                : <div className="text-secondary">Премия делится в тех же долях, что и фикс.</div>}
        </>}
    </>;
}
