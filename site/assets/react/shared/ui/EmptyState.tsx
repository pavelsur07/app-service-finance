import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';

interface EmptyStateProps {
    title?: ReactNode;
    hint?: ReactNode;
    className?: string;
    children?: ReactNode;
    as?: 'div' | 'p';
}

/** Действия и дополнительные пояснения оставляем экрану, включая проверку прав. */
export function EmptyState({ title, hint, className, children, as: Tag = 'div' }: EmptyStateProps): JSX.Element {
    return (
        <Tag className={cn('vf-ops-empty', className)}>
            {title != null && <div className="vf-ops-empty__title">{title}</div>}
            {hint != null && <EmptyHint>{hint}</EmptyHint>}
            {children}
        </Tag>
    );
}

interface EmptyHintProps {
    children: ReactNode;
}

export function EmptyHint({ children }: EmptyHintProps): JSX.Element {
    return <div className="vf-ops-empty__hint">{children}</div>;
}

export function LoadingState(): JSX.Element {
    return <div className="vf-ops-empty" role="status">Загрузка…</div>;
}
