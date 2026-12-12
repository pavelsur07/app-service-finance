import { cn } from '@/react/shared/lib/cn';
import { splitAmount } from '@/react/shared/format/amount';
import type { AmountOptions } from '@/react/shared/format/amount';

export interface AmountProps extends AmountOptions {
    value: string;
    /** Приход — зелёный. Красный для сумм не используется. */
    income?: boolean;
    /** Символ валюты после числа, приглушённо; рубль в таблицах — в заголовке колонки. */
    currency?: string | null;
}

/** Сумма DS-Money, как Twig `vf_amount`: копейки и ноль приглушены. */
export function Amount({ value, income = false, currency = null, ...options }: AmountProps): JSX.Element {
    const { whole, minor, zero } = splitAmount(value, options);

    return (
        <span className={cn('vf-amount', zero ? 'vf-amount--zero' : income && 'vf-amount--income')}>
            {whole}
            {minor !== '' && <span className="vf-amount__minor">{minor}</span>}
            {currency && <>{' '}<span className="vf-amount__currency">{currency}</span></>}
        </span>
    );
}
