import { useId } from 'react';
import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { usePopover } from '@/react/shared/ui/usePopover';

export interface FilterPillProps {
    label: string;
    active: boolean;
    dialogLabel: string;
    /** `vf-ops-pop--sm` — узкое окно. */
    popClassName?: string;
    children: (close: () => void) => ReactNode;
}

/** Пилюля фильтра `.vf-ops-pill` с окном `.vf-ops-pop` под ней. */
export function FilterPill({ label, active, dialogLabel, popClassName, children }: FilterPillProps): JSX.Element {
    const popover = usePopover();
    const popId = useId();

    return (
        <div className="dropdown" ref={popover.rootRef} onKeyDown={popover.onKeyDown}>
            <button
                ref={popover.buttonRef}
                type="button"
                className={cn('vf-ops-pill', active && 'active')}
                aria-haspopup="dialog"
                aria-expanded={popover.open}
                aria-controls={popover.open ? popId : undefined}
                onClick={popover.toggle}
            >
                <span className="vf-ops-pill__label">{label}</span>
                <i className="ti ti-chevron-down" aria-hidden="true" />
            </button>
            {popover.open && (
                <div id={popId} className={cn('dropdown-menu show vf-ops-pop', popClassName)} role="dialog" aria-label={dialogLabel}>
                    {children(popover.close)}
                </div>
            )}
        </div>
    );
}
