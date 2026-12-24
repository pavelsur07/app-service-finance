import { useState, type ReactNode } from 'react';
import { Modal } from '@/react/shared/ui/Modal';
import { useReportScreen } from './useReportScreen';

interface ToolbarProps {
    viewport: HTMLElement;
    title: string;
    filtered: boolean;
    canExpand: boolean;
    allExpanded: boolean;
    toggleAll: () => void;
    /** Без фильтров кнопки «Фильтры» на узком экране нет. */
    children?: ReactNode;
    columns?: readonly unknown[];
    moreLabel?: string;
}

export function ReportToolbar({ viewport, title, filtered, canExpand, allExpanded, toggleAll,
    children: filters, columns, moreLabel = 'Ещё периоды справа' }: ToolbarProps): JSX.Element {
    const screen = useReportScreen(viewport, columns);
    const [menuHidden, setMenuHidden] = useState(false);
    const [filtersOpen, setFiltersOpen] = useState(false);
    const expandLabel = allExpanded ? 'Свернуть все' : 'Развернуть все';
    const screenLabel = screen.fullscreen ? 'Выйти из полноэкранного режима' : 'На весь экран';

    return (
        <div className="card vf-card report-tools d-print-none">
            <button className="btn btn-sm report-sidebar-toggle" type="button" aria-expanded={!menuHidden}
                onClick={() => setMenuHidden(!menuHidden)}>
                {menuHidden ? 'Показать меню' : 'Скрыть меню'}
            </button>
            {screen.narrow && filters ? (
                <>
                    <button type="button" className="btn btn-sm" aria-haspopup="dialog" onClick={() => setFiltersOpen(true)}>
                        Фильтры{filtered && ' •'}
                    </button>
                    {filtersOpen && (
                        <Modal title={title} onClose={() => setFiltersOpen(false)}>
                            <div className="report-mobile-filters">{filters}</div>
                        </Modal>
                    )}
                </>
            ) : filters}
            <div className="report-actions">
                {canExpand && (
                    <button type="button" className="btn btn-sm btn-ghost-secondary" title={expandLabel} aria-label={expandLabel}
                        onClick={toggleAll}>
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
                    <button type="button" className="btn btn-sm btn-primary" title={moreLabel} aria-label={moreLabel}
                        onClick={screen.scrollRight}>→</button>
                )}
            </div>
        </div>
    );
}
