import { Floating } from '@/react/shared/ui/Floating';
import { useId } from 'react';
import type { ButtonHTMLAttributes, ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { usePopover } from '@/react/shared/ui/usePopover';

export interface FilterPillProps {
    label: string;
    active: boolean;
    /** Значок перед подписью: `ti-calendar`. */
    icon?: string;
    dialogLabel: string;
    /** `vf-ops-pop--sm` — узкое окно. */
    popClassName?: string;
    /** Поле формы во всю ширину вместо пилюли. */
    wide?: boolean;
    children: (close: () => void) => ReactNode;
    /** Пилюля как поле формы: id для `<label htmlFor>`, связь с ошибкой. */
    buttonProps?: Pick<ButtonHTMLAttributes<HTMLButtonElement>, 'id' | 'aria-invalid' | 'aria-describedby' | 'aria-label' | 'aria-required'>;
}

/** Пилюля фильтра `.vf-ops-pill` с окном `.vf-ops-pop` под ней. */
export function FilterPill({
    label,
    active,
    icon,
    dialogLabel,
    popClassName,
    wide = false,
    children,
    buttonProps,
}: FilterPillProps): JSX.Element {
    const popover = usePopover();
    const popId = useId();

    return (
        <div className="dropdown" ref={popover.rootRef}>
            <button
                {...buttonProps}
                ref={popover.buttonRef}
                type="button"
                className={cn('vf-ops-pill', wide && 'vf-ops-pill--field', active && 'active')}
                aria-haspopup="dialog"
                aria-expanded={popover.open}
                aria-controls={popover.open ? popId : undefined}
                onClick={popover.toggle}
            >
                {icon !== undefined && <i className={`ti ${icon}`} aria-hidden="true" />}
                <span className="vf-ops-pill__label">{label}</span>
                <i className="ti ti-chevron-down" aria-hidden="true" />
            </button>
            {popover.open && (
                <Floating anchor={popover.buttonRef} close={popover.close}>
                    <div
                        id={popId}
                        className={cn('dropdown-menu show vf-ops-pop', popClassName)}
                        role="dialog"
                        aria-label={dialogLabel}
                    >
                        {children(popover.close)}
                    </div>
                </Floating>
            )}
        </div>
    );
}
