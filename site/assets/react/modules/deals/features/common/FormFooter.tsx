import { useEffect, useRef, useState } from 'react';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { navClick } from '@/react/shared/lib/navClick';

interface Props {
    dirty: boolean;
    busy: boolean;
    back: string;
    createLabel?: string;
    disabled?: boolean;
}
export function FormFooter({ dirty, busy, back, createLabel, disabled }: Props) {
    const [confirm, setConfirm] = useState(false);
    const leaving = useRef(false);
    useEffect(() => {
        if (!dirty) return;
        const guard = (e: BeforeUnloadEvent) => {
            if (!leaving.current) {
                e.preventDefault();
                e.returnValue = true;
            }
        };
        window.addEventListener('beforeunload', guard);
        return () => window.removeEventListener('beforeunload', guard);
    }, [dirty]);
    return (
        <div className="vf-docform-footer vf-df-footer">
            <span className={'vf-docform-footer__state' + (dirty ? ' is-dirty' : '')}>
                {dirty ? 'Есть несохранённые изменения' : createLabel ? 'Поля со звёздочкой обязательны' : 'Изменений нет'}
            </span>
            <div className="btn-list ms-auto">
                <a
                    href={back}
                    className={'btn' + (busy ? ' disabled' : '')}
                    onClick={dirty ? navClick(() => setConfirm(true)) : undefined}
                >
                    Отмена
                </a>
                <button type="submit" className="btn btn-primary" disabled={busy || disabled || (!createLabel && !dirty)}>
                    {busy ? 'Сохранение…' : (createLabel ?? 'Сохранить')}
                </button>
            </div>
            {confirm && (
                <ConfirmDialog
                    text="Уйти без сохранения?"
                    confirmLabel="Уйти"
                    busyLabel="Переход…"
                    confirmClass="btn-danger"
                    onClose={() => setConfirm(false)}
                    onConfirm={async () => {
                        leaving.current = true;
                        window.location.assign(back);
                    }}
                />
            )}
        </div>
    );
}
