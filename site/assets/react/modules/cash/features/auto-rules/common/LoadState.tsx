import type { ReactNode } from 'react';
import { useDelayedBusy } from '@/react/shared/lib/useDelayedBusy';
import { SkeletonBar } from '@/react/shared/ui/Skeleton';
import type { Resource } from '@/react/shared/lib/useResource';
import { ROUTES } from './routes';

export interface LoadStateProps<T> {
    resource: Resource<T>;
    /** Скелет первой загрузки той же геометрии, с `role="status"` «Загружаю …». */
    skeleton: ReactNode;
    /** Страница без параметров — для «Сбросить фильтры» при неверном адресе. */
    resetHref: string;
    /** Подпись ссылки `resetHref`. */
    resetLabel?: string;
    /** Куда вести, когда записи нет (404); по умолчанию — список правил. */
    notFound?: { href: string; label: string };
    /** Внутри карточки: ошибке и скелету нужны свои отступы. */
    inCard?: boolean;
    children: (data: T) => ReactNode;
}

/**
 * Состояния загрузки по plan.md «Решения» п. 8: скелет — через 300 мс и не меньше 300 мс;
 * перечитывание — прежние данные бледнеют и недоступны; ошибка — текст и «Повторить»,
 * неверный адрес — «Сбросить фильтры».
 */
export function LoadState<T>({ resource, skeleton, resetHref, resetLabel = 'Сбросить фильтры', notFound = { href: ROUTES.index(), label: 'К списку правил' }, inCard = false, children }: LoadStateProps<T>): JSX.Element | null {
    const busy = useDelayedBusy(resource.loading && resource.data === null);

    if (resource.error !== null) {
        return (
            // `key`: иначе React отдаст ошибке узел с данными, а на нём остался `inert`, и «Повторить» не нажать.
            <div key="error" className={inCard ? 'alert alert-danger m-3' : 'alert alert-danger'} role="alert">
                <div>{resource.error}</div>
                <div className="mt-2">
                    {resource.notFound
                        ? <a href={notFound.href} className="btn btn-sm">{notFound.label}</a>
                        : resource.invalid
                            ? <a href={resetHref} className="btn btn-sm">{resetLabel}</a>
                            : <button type="button" className="btn btn-sm" onClick={resource.reload}>Повторить</button>}
                </div>
            </div>
        );
    }
    if (resource.data === null) {
        return busy ? <div className={inCard ? 'p-3' : undefined}>{skeleton}</div> : null;
    }

    return (
        <div
            className={resource.loading ? 'opacity-50' : undefined}
            aria-busy={resource.loading}
            // Пока грузится новое, прежнее недоступно ни мышью, ни с клавиатуры (`inert` нет в типах React 18).
            ref={(el) => el?.toggleAttribute('inert', resource.loading)}
        >
            {children(resource.data)}
        </div>
    );
}

export interface BlockSkeletonProps {
    /** «Загружаю проверку» — для экранного диктора. */
    label: string;
    lines?: number;
}

/** Скелет карточки: полосы вместо текста. */
export function BlockSkeleton({ label, lines = 3 }: BlockSkeletonProps): JSX.Element {
    return (
        <div className="card card-body mb-3" role="status" aria-busy="true" data-skeleton>
            <span className="visually-hidden">{label}…</span>
            {Array.from({ length: lines }, (_, i) => (
                <div key={i} className="mb-2" aria-hidden="true"><SkeletonBar width={i % 2 === 0 ? 'full' : 'medium'} /></div>
            ))}
        </div>
    );
}
