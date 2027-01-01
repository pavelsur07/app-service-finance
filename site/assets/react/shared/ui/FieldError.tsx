import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';

interface FieldErrorProps {
    children: ReactNode;
    id?: string;
    className?: string;
    role?: 'alert';
}

/** id связывает ошибку с полем через aria-describedby. */
export function FieldError({ id, role, className, children }: FieldErrorProps): JSX.Element {
    return <div className={cn('invalid-feedback d-block', className)} id={id} role={role}>{children}</div>;
}
