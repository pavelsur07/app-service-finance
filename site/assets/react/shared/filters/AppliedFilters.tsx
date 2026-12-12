import { navClick } from '@/react/shared/lib/navClick';

export interface AppliedFilter {
    label: string;
    /** Адрес без этого фильтра. */
    href: string;
    onRemove: () => void;
}

export interface AppliedFiltersProps {
    items: readonly AppliedFilter[];
    resetHref: string;
    onResetAll: () => void;
}

/** Строка «Применено»: пилюли с крестиком и «Сбросить всё». */
export function AppliedFilters({ items, resetHref, onResetAll }: AppliedFiltersProps): JSX.Element | null {
    if (items.length === 0) {
        return null;
    }

    return (
        <div className="vf-ops-applied">
            <span className="vf-ops-label">Применено</span>
            {items.map((item) => (
                <span key={item.label} className="vf-ops-chip">
                    {item.label}
                    <a href={item.href} aria-label={`Снять фильтр «${item.label}»`} onClick={navClick(item.onRemove)}>
                        <i className="ti ti-x" aria-hidden="true" />
                    </a>
                </span>
            ))}
            <a href={resetHref} className="small fw-medium" onClick={navClick(onResetAll)}>Сбросить всё</a>
        </div>
    );
}
