import { ApiError } from '@/api/client';

export interface Notice {
    variant: 'success' | 'warning' | 'danger';
    text: string;
}

export interface NoticeBarProps {
    notice: Notice | null;
    onClose: () => void;
}

/** Итог действия вверху острова вместо flash-тоста и браузерного alert. */
export function NoticeBar({ notice, onClose }: NoticeBarProps): JSX.Element | null {
    if (notice === null) {
        return null;
    }

    return (
        <div className={`alert alert-${notice.variant} alert-dismissible mb-3`} role={notice.variant === 'danger' ? 'alert' : 'status'}>
            <span>{notice.text}</span>
            <button type="button" className="btn-close" aria-label="Закрыть" onClick={onClose} />
        </div>
    );
}

/** Текст ошибки сервера; сеть и непредвиденное — `fallback`. */
export function errorText(e: unknown, fallback = 'Не удалось выполнить запрос. Попробуйте ещё раз.'): string {
    return e instanceof ApiError && e.status !== 0 ? e.message : fallback;
}
