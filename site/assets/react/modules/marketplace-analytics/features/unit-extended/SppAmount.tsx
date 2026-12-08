import React from 'react';
import { formatMoney } from '@/react/shared/format/number';

interface SppAmountProps {
    value: number | null;
    missingRows: number;
}

/** Сумма, посчитанная от цены с СПП; «*» — часть операций без этой цены в неё не вошла. */
const SppAmount: React.FC<SppAmountProps> = ({ value, missingRows }) => (
    <>
        {formatMoney(value)}
        {value !== null && missingRows > 0 && (
            <span
                className="text-muted ms-1"
                title={`Сумма неполная: операций без цены с СПП — ${missingRows.toLocaleString('ru-RU')}`}
            >
                *
            </span>
        )}
    </>
);

export default SppAmount;
