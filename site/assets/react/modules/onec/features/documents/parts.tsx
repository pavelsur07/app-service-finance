import { LoadingState } from '@/react/shared/ui/EmptyState';
import { currencySymbol } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import type { InvoiceStatus, Period } from './documents.types';
import { precision } from './precision';

const STATUS: Record<InvoiceStatus, { label: string; className: string }> = {
    not_paid: { label: 'Не оплачен', className: 'bg-secondary-lt' },
    partially_paid: { label: 'Оплачен частично', className: 'bg-azure-lt' },
    paid: { label: 'Оплачен', className: 'bg-green-lt' },
    cancelled: { label: 'Отменён', className: 'bg-red-lt' },
    unknown: { label: 'Неизвестно', className: 'bg-yellow-lt' },
};

export const periodText = ({ from, to }: Period): string => `${formatDateRu(from)}–${formatDateRu(to)}`;

export interface MoneyProps {
    value: string | null;
    currency?: string | null;
}

/** Сумма из 1С; неизвестная — прочерк. */
export function Money({ value, currency = null }: MoneyProps): JSX.Element {
    return value === null
        ? <span className="text-secondary">—</span>
        : <Amount value={value} decimals={precision(value, 2)} currency={currency === null ? null : currencySymbol(currency)} />;
}

export interface StatusBadgesProps {
    status: InvoiceStatus;
    posted: boolean;
}

export function StatusBadges({ status, posted }: StatusBadgesProps): JSX.Element {
    return (
        <>
            <span className={`badge vf-status ${STATUS[status].className}`}>{STATUS[status].label}</span>
            {!posted && <>{' '}<span className="badge bg-secondary-lt">Не проведён</span></>}
        </>
    );
}

export interface LoadStateProps {
    loading: boolean;
    empty: boolean;
    error: string | null;
    /** `null` — повтор не поможет (нет доступа или записи). */
    onRetry: (() => void) | null;
}

/** Ошибка или первая загрузка; пока на экране прежние данные — ничего. */
export function LoadState({ loading, empty, error, onRetry }: LoadStateProps): JSX.Element | null {
    if (error !== null) {
        return (
            <div className="alert alert-danger m-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                <span>{error}</span>
                {onRetry !== null && <button type="button" className="btn btn-sm" disabled={loading} onClick={onRetry}>Повторить</button>}
            </div>
        );
    }

    return empty ? <LoadingState /> : null;
}
