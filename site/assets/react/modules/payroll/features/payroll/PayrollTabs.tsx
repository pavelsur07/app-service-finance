import type { PayrollProps } from './payroll.types';

export function PayrollTabs({ staffTab, month }: Pick<PayrollProps, 'staffTab' | 'month'>): JSX.Element {
    return <div className="card-header">
        <ul className="nav nav-tabs card-header-tabs">
            {['Начисления', 'Сотрудники'].map((label, index) => {
                const staff = index === 1;
                return <li className="nav-item" key={label}>
                    <a className={staff === staffTab ? 'nav-link active' : 'nav-link'} aria-current={staff === staffTab ? 'page' : undefined}
                        href={'/payroll?month=' + month + (staff ? '&tab=employees' : '')}>{label}</a>
                </li>;
            })}
        </ul>
    </div>;
}
