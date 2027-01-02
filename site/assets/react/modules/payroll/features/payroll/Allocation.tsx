import { useState } from 'react';
import { ReferenceField, ReferenceCell } from '@/react/shared/reference-picker';
import { allocationChoices } from './allocationChoices';
import { Amount } from '@/react/shared/ui/Amount';
import { formatDecimal } from '@/react/shared/format/amount';
import { add } from './summary';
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
    projects: ReturnType<typeof allocationChoices>['projects'];
    values: Values;
    errors?: Readonly<Record<string, string>>;
    prefix: string;
    bonus?: string;
    change: (values: Values) => void;
}

function Split({label, projects, values, change, bonus, errors, prefix}: SplitProps): JSX.Element {
    const percent = bonus === undefined;
    const target = percent ? '100.00' : add('0', bonus);
    const rows = Object.entries(values);
    const allocated = rows.reduce((total, [, value]) => add(total, value), '0');
    const available = !('' in values) && projects.some(p => p.selectable && !(p.id in values));
    return <fieldset className="mb-3">
        <legend className="form-label">{label}</legend>
        {rows.map(([project, value], index) => {
            const error = errors?.[prefix + project];
            const replace = (key: string, amount: string): void => {
                const next = rows.slice();
                next[index] = [key, amount];
                change(Object.fromEntries(next));
            };
            return <div key={project} className="row g-2 mb-2">
                <div className="col">
                    <ReferenceCell
                        tree
                        dictionary="projects"
                        buttonProps={{ 'aria-invalid': Boolean(error), 'aria-label': 'Проект ' + (index + 1) }}
                        items={projects.map((p) => ({ ...p, disabled: p.id !== project && p.id in values }))}
                        value={project}
                        placeholder="Выберите проект"
                        onChange={(id) => replace(id, value)}
                    />
                    {error && <small className="text-danger" role="alert">{error}</small>}
                </div>
                <div className="col-5"><Decimal label={label + ' ' + (index + 1)} value={value} onChange={v => replace(project, v)} /></div>
                <div className="col-auto"><button type="button" className="btn btn-icon btn-ghost-secondary" disabled={rows.length === 1}
                    aria-label="Убрать проект" onClick={() => change(Object.fromEntries(rows.filter(([id]) => id !== project)))}><i className="ti ti-x" aria-hidden="true" /></button></div>
            </div>;
        })}
        <div className="d-flex flex-wrap gap-2 align-items-center justify-content-between">
            {available && <button className="btn btn-link px-0" type="button" onClick={() => change({...values, '': ''})}>+ Добавить проект</button>}
            <span className={allocated === target ? 'text-secondary' : 'text-warning'} role="status">
                Распределено {percent ? formatDecimal(allocated, 2).replace(/,00$/, '') + '%' :
                    <><Amount value={allocated} /> из <Amount value={target} currency="₽" /></>}
            </span>
        </div>
    </fieldset>;
}

interface AllocationProps {
    line: Line;
    choices: Choices;
    monthly: boolean;
    fields?: Readonly<Record<string, string>>;
    update: (patch: Partial<Line>) => void;
}

export function Allocation({line, choices, monthly, update, fields}: AllocationProps): JSX.Element {
    const separate = Object.keys(line.bonuses).length > 0;
    const { projects, centers } = allocationChoices(choices,line);
    const [cleared, setCleared] = useState(false);
    const change = (patch: Partial<Line>): void => {
        const next = {...line,...patch};
        const invalid = !!next.center && !allocationChoices(choices,next).centers.some(c=>c.id===next.center);
        setCleared(invalid);
        update(invalid ? {...patch, center:''} : patch);
    };
    return <>
        <label className="form-label" htmlFor="payroll-category">Статья ОПиУ</label>
        <ReferenceField
            tree
            dictionary="pl"
            buttonProps={{ id: 'payroll-category' }}
            items={choices.categoryTree ?? Object.entries(choices.categories).map(([id, name]) => ({ id, name }))}
            value={line.category}
            allLabel="Выберите расходную статью"
            placeholder="Выберите расходную статью"
            onChange={(category) => update({ category })}
        />
        <label className="form-label" htmlFor="payroll-center">ЦФО</label>
        <ReferenceField
            dictionary="centers"
            items={centers}
            buttonProps={{ id: 'payroll-center' }}
            value={line.center}
            allLabel="Без ЦФО"
            placeholder="Без ЦФО"
            onChange={(center) => change({ center })}
        />
        {cleared && <small role="status">ЦФО сброшен. Выберите центр для всех проектов распределения.</small>}
        <p className="text-secondary">Распределите 100% фикса. Для общих расходов выберите проект «Общий».</p>
        <Split label="Доля фикса, %" projects={projects} errors={fields} prefix={line.id + '.shares.'} values={line.shares} change={shares => change({shares})} />
        {monthly && <>
            <label className="form-check form-switch">
                <input type="checkbox" className="form-check-input" checked={separate}
                    onChange={e => change({bonuses:e.target.checked ? {'':line.bonus} : {}})} />
                Распределить премию отдельно
            </label>
            {separate ? <Split label="Премия, ₽" bonus={line.bonus} projects={projects} errors={fields} prefix={line.id + '.bonuses.'} values={line.bonuses} change={bonuses => change({bonuses})} />
                : <div className="text-secondary">Премия делится в тех же долях, что и фикс.</div>}
        </>}
    </>;
}
