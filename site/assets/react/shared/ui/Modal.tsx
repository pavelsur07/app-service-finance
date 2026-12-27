import { useId } from 'react';
import type { ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { cn } from '@/react/shared/lib/cn';
import { useDialog } from './useDialog';

export interface ModalProps {
    title: ReactNode;
    onClose: () => void;
    children: ReactNode;
    footer?: ReactNode;
    scrollable?: boolean;
    /** Ширина окна с таблицей. */
    size?: 'xl';
    /** Пока идёт запрос — крестик и клик мимо не закрывают. */
    busy?: boolean;
}

/** Модальное окно Tabler на состоянии React (не Bootstrap JS). */
export function Modal({ title, onClose, children, footer, scrollable = false, size, busy = false }: ModalProps): JSX.Element {
    const close = (): void => {
        if (!busy) {
            onClose();
        }
    };
    const ref = useDialog(close);
    const titleId = useId();

    return createPortal(
        <>
            <div
                className="modal fade show d-block"
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                onMouseDown={(event) => event.target === event.currentTarget && close()}
            >
                <div className={cn('modal-dialog modal-dialog-centered', scrollable && 'modal-dialog-scrollable', size && `modal-${size}`)}>
                    <div className="modal-content" ref={ref} tabIndex={-1}>
                        <div className="modal-header">
                            <h5 className="modal-title" id={titleId}>{title}</h5>
                            <button type="button" className="btn-close" aria-label="Закрыть" disabled={busy} onClick={close} />
                        </div>
                        <div className="modal-body">{children}</div>
                        {footer !== undefined && <div className="modal-footer">{footer}</div>}
                    </div>
                </div>
            </div>
            <div className="modal-backdrop fade show" />
        </>,
        document.body,
    );
}
