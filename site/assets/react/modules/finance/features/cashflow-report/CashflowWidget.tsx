import { useState } from 'react';
import { createPortal } from 'react-dom';
import { loadSetting, readBranches, saveSetting } from '@/react/shared/report/preferences';
import { ReportToolbar } from '@/react/shared/report/ReportToolbar';
import { toggleBranch } from './branches';
import { CashflowView, ReportFilters } from './CashflowView';
import type { ReportProps } from './CashflowView';
import { reportUrl } from './reportUrl';

interface WidgetProps extends ReportProps {
    toolbar: HTMLElement;
    viewport: HTMLElement;
}

export function CashflowWidget({ toolbar, viewport, ...props }: WidgetProps): JSX.Element {
    // Порядок обхода дерева и идентификаторы одинаковы для всех валют.
    const rows = props.tables[0]?.rows ?? [];
    const branches = rows.flatMap(row => row.expandable && row.id ? [row.id] : []);
    const company = viewport.closest<HTMLElement>('[data-page-company]')?.dataset.pageCompany;
    const key = 'vf.cashflow.expanded.' + company;
    const [expanded, setExpanded] = useState<ReadonlySet<string>>(() =>
        readBranches(company ? loadSetting('sessionStorage', key) : null, branches));
    const update = (next: Set<string>): void => {
        setExpanded(next);
        if (company) saveSetting('sessionStorage', key, JSON.stringify([...next]));
    };
    const allExpanded = branches.length === expanded.size;
    const filters = <ReportFilters {...props} href={change => reportUrl(props.query, change)} />;
    return (
        <>
            {createPortal(
                <ReportToolbar viewport={viewport} title="Фильтры ДДС" filtered={Boolean(props.resetUrl)}
                    canExpand={branches.length > 0} allExpanded={allExpanded}
                    toggleAll={() => update(new Set(allExpanded ? [] : branches))}>
                    {filters}
                </ReportToolbar>,
                toolbar,
            )}
            <CashflowView {...props} expanded={expanded} toggle={id => update(toggleBranch(rows, expanded, id))} />
        </>
    );
}
