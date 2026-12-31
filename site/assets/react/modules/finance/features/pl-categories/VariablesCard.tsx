import { useState } from 'react';
import { cn } from '@/react/shared/lib/cn';
import type { FormOptions } from './plCategories.types';

export interface VariablesCardProps {
    variables: FormOptions['variables'];
    disabled: boolean;
    onInsert: (code: string) => void;
}

/** Имена — App\Finance\Report\PlFormulaVariables::NAMES. */
const SYSTEM = [
    { code: 'VAT_RATE', name: 'Ставка НДС, %' },
    { code: 'TAX_RATE', name: 'Ставка налога УСН / АУСН, %' },
    { code: 'FX_DIFFERENCE', name: 'Курсовая разница, ₽' },
];

const OPERATORS = [[' + ', '+'], [' - ', '−'], [' * ', '×'], [' / ', '÷'], ['( ', '('], [' )', ')']] as const;

/** Коды для формулы: клик вставляет код на место курсора. */
export function VariablesCard({ variables, disabled, onInsert }: VariablesCardProps): JSX.Element {
    const tabs = [
        { label: 'Доходы', tone: 'green', items: variables.filter((item) => item.flow === 'INCOME'), empty: 'Нет доступных переменных доходов.' },
        { label: 'Расходы', tone: 'red', items: variables.filter((item) => item.flow === 'EXPENSE'), empty: 'Нет доступных переменных расходов.' },
        { label: 'Расчётные', tone: 'blue', items: variables.filter((item) => item.type === 'KPI'), empty: 'Нет доступных расчётных переменных.' },
        { label: 'Системные', tone: 'secondary', items: SYSTEM, empty: '' },
    ];
    const [active, setActive] = useState(0);
    const tab = tabs[active] ?? tabs[0];

    return (
        <section className="card" aria-label="Переменные">
            <div className="card-header">
                <h2 className="card-title">Переменные</h2>
                <div className="card-actions text-secondary small">Клик — вставить в формулу</div>
            </div>
            <div className="card-body">
                <div className="btn-list mb-3" role="group" aria-label="Вид переменных">
                    {tabs.map((item, index) => (
                        <button key={item.label} type="button" className={cn('btn btn-sm', index === active && 'active')} aria-pressed={index === active} onClick={() => setActive(index)}>{item.label}</button>
                    ))}
                </div>
                <div className="d-flex flex-column gap-2">
                    {tab.items.map((item) => (
                        <button key={item.code} type="button" className="btn justify-content-between" data-code={item.code} disabled={disabled} onClick={() => onInsert(item.code)}>
                            <span className="text-truncate text-start" title={item.name}>{item.name}</span>
                            <span className={`badge bg-${tab.tone}-lt ms-2 font-monospace flex-shrink-0`}>{item.code}</span>
                        </button>
                    ))}
                    {tab.items.length === 0 && <p className="text-secondary small mb-0">{tab.empty}</p>}
                </div>
                {tab.label === 'Системные' && (
                    <>
                        <p className="text-secondary small mt-3 mb-0">Действующие ставки из налогового профиля компании на конец периода отчёта. Пример: REV_TOTAL * TAX_RATE / 100.</p>
                        <p className="text-secondary small mt-2 mb-0">Курсовая разница — та же строка отчёта ДДС в рублях, по компании в целом: в разрезе проектов и ЦФО она равна 0.</p>
                    </>
                )}
                <div className="btn-list mt-3" role="group" aria-label="Операторы">
                    {OPERATORS.map(([token, label]) => <button key={token} type="button" className="btn btn-icon" disabled={disabled} onClick={() => onInsert(token)}>{label}</button>)}
                </div>
            </div>
        </section>
    );
}
