import { useId, useRef, useState, useCallback, useEffect, useMemo } from 'react';
import type { FilterPillProps } from '../filters/FilterPill';
import { Floating } from '../ui/Floating';
import { ReferencePanel } from './ReferencePanel';
import type { PanelProps } from './ReferencePanel';
import { indexItems } from './model';

interface Props extends PanelProps {
    renderPanel?: (props: PanelProps) => JSX.Element;
    active?: boolean;
    autoOpen?: boolean;
    value?: string;
    onChange?: (id: string) => void;
    placeholder?: string;
    label?: string;
    dialogLabel?: string;
    buttonProps?: FilterPillProps['buttonProps'] & { 'aria-disabled'?: boolean };
    disabled?: boolean;
    icon?: string;
    size?: 's' | 'm';
    name?: string;
}
interface TriggerProps extends Props {
    variant: 'field' | 'pill' | 'cell';
}
function Trigger({
    variant,
    renderPanel = (props) => <ReferencePanel {...props} />,
    active: activeOverride,
    value,
    selectedId = value,
    onChange,
    onSelect,
    selectedIds,
    onApply,
    label,
    placeholder,
    dialogLabel,
    buttonProps,
    disabled,
    icon,
    autoOpen = false,
    size = 'm',
    name,
    ...panel
}: TriggerProps): JSX.Element {
    const uid = useId();
    const valueId = buttonProps?.['aria-label'] ? uid + '-value' : undefined;
    const describedBy = [valueId, buttonProps?.['aria-describedby']].filter(Boolean).join(' ');
    const button = useRef<HTMLButtonElement>(null);
    const [open, setOpen] = useState(autoOpen && !disabled);
    const close = useCallback(() => {
        setOpen(false);
        button.current?.focus({ preventScroll: true });
    }, []);
    useEffect(() => {
        if (!open) return;
        const outside = (e: PointerEvent): void => {
            if (!button.current?.contains(e.target as Node) && !document.getElementById(uid)?.contains(e.target as Node))
                setOpen(false);
        };
        document.addEventListener('pointerdown', outside);
        return () => document.removeEventListener('pointerdown', outside);
    }, [uid, open]);
    const index = useMemo(() => indexItems(panel.items), [panel.items]);
    const current = selectedId ? index.map.get(selectedId) : undefined;
    const active = activeOverride ?? (!!selectedId || !!selectedIds?.length);
    const title =
        label ??
        current?.name ??
        (selectedId ? 'Недоступное значение' : selectedIds?.length ? 'Выбрано: ' + selectedIds.length : (placeholder ?? 'Выберите значение'));
    const reason =
        current?.disabledReason ??
        (current?.archived ? 'В архиве' : '');
    return (
        <div className={'vf-reference-' + variant} data-size={size}>
            {name && <input type="hidden" name={name} value={selectedId ?? ''} />}
            <button
                {...buttonProps}
                type="button"
                value={selectedId}
                disabled={disabled}
                ref={button}
                className={
                    variant === 'field' ? '' : variant === 'cell' ? 'btn btn-sm' : 'vf-ops-pill' + (active ? ' active' : '')
                }
                aria-describedby={describedBy || undefined}
                aria-haspopup="dialog"
                aria-expanded={open}
                aria-controls={open ? uid : undefined}
                onClick={() => !buttonProps?.['aria-disabled'] && setOpen(!open)}
                onKeyDown={(e) => {
                    if (e.key === 'ArrowDown' && !buttonProps?.['aria-disabled']) {
                        e.preventDefault();
                        setOpen(true);
                    }
                }}
            >
                {icon && <i className={'ti ' + icon} />}
                <span id={valueId} className={variant === 'pill' ? 'vf-ops-pill__label' : ''}>
                    {title}
                    {reason && ' · ' + reason}
                </span>
                <i className="ti ti-chevron-down" aria-hidden />
            </button>
            {variant === 'field' && <small title={current?.path}>{current?.path}</small>}
            {open && (
                <Floating reference anchor={button} close={close}>
                    <div id={uid} className="vf-reference-window" role="dialog" aria-label={dialogLabel ?? placeholder ?? title}>
                        {renderPanel({
                            ...panel, close, selectedId, selectedIds,
                            onSelect: (item) => {
                                close();
                                onSelect?.(item);
                                onChange?.(item?.id ?? '');
                            },
                            onApply: onApply && ((ids) => {
                                close();
                                onApply(ids);
                            }),
                        })}
                    </div>
                </Floating>
            )}
        </div>
    );
}
export function ReferenceField(props: Props): JSX.Element {
    return <Trigger {...props} variant="field" />;
}
export function ReferencePill(props: Props): JSX.Element {
    return <Trigger {...props} variant="pill" />;
}
export function ReferenceCell(props: Props): JSX.Element {
    return <Trigger {...props} variant="cell" />;
}
