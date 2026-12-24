import { useState } from 'react';
import { createPortal } from 'react-dom';
import { Modal } from '@/react/shared/ui/Modal';
import { loadSetting, readBranches, saveSetting } from '@/react/shared/report/preferences';
import { useReportScreen } from '@/react/shared/report/useReportScreen';
import { toggleBranch } from './branches';
import { CashflowView, ReportFilters } from './CashflowView';
import type { ReportProps } from './CashflowView';
import { reportUrl } from './reportUrl';

interface WidgetProps extends ReportProps {
    toolbar: HTMLElement;
    viewport: HTMLElement;
}

export function CashflowWidget({ toolbar, viewport, ...props }: WidgetProps): JSX.Element {
    const screen = useReportScreen(viewport);
    const [menuHidden, setMenuHidden] = useState(false);
    const [filtersOpen, setFiltersOpen] = useState(false);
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
    const expandLabel = allExpanded ? 'Свернуть все' : 'Развернуть все';
    const screenLabel = screen.fullscreen ? 'Выйти из полноэкранного режима' : 'На весь экран';

    return (
        <>
            {createPortal(
                <div className="card vf-card report-tools">
                    <button className="btn btn-sm report-sidebar-toggle" type="button" aria-expanded={!menuHidden}
                        onClick={() => setMenuHidden(!menuHidden)}>
                        {menuHidden ? 'Показать меню' : 'Скрыть меню'}
                    </button>
                    {screen.narrow ? (
                        <>
                            <button type="button" className="btn btn-sm" aria-haspopup="dialog" onClick={() => setFiltersOpen(true)}>
                                Фильтры{props.resetUrl && ' •'}
                            </button>
                            {filtersOpen && (
                                <Modal title="Фильтры ДДС" onClose={() => setFiltersOpen(false)}>
                                    <div className="cf-mobile-filters">{filters}</div>
                                </Modal>
                            )}
                        </>
                    ) : filters}
                    <div className="report-actions">
                        {branches.length > 0 && (
                            <button type="button" className="btn btn-sm btn-ghost-secondary" title={expandLabel} aria-label={expandLabel}
                                onClick={() => update(new Set(allExpanded ? [] : branches))}>
                                {screen.narrow ? (allExpanded ? '−' : '+') : expandLabel}
                            </button>
                        )}
                        <button type="button" className="btn btn-sm" aria-pressed={screen.compact} onClick={screen.toggleDensity}
                            aria-label="Компактный режим" title="Компактный режим">
                            <span aria-hidden="true">☰</span>{!screen.narrow && <span className="ms-2">Компактно</span>}
                        </button>
                        <button type="button" className="btn btn-sm" title={screenLabel} aria-label={screenLabel}
                            aria-pressed={screen.fullscreen} onClick={screen.toggleFullscreen}>
                            <span aria-hidden="true">{screen.fullscreen ? '↙' : '⛶'}</span>
                            {!screen.narrow && <span className="ms-2">{screen.fullscreen ? 'Выйти' : 'На весь экран'}</span>}
                        </button>
                        {screen.moreRight && (
                            <button type="button" className="btn btn-sm btn-primary" title="Ещё периоды справа" aria-label="Ещё периоды справа"
                                onClick={screen.scrollRight}>→</button>
                        )}
                    </div>
                </div>,
                toolbar,
            )}
            <CashflowView {...props} expanded={expanded} toggle={id => update(toggleBranch(rows, expanded, id))} />
        </>
    );
}
