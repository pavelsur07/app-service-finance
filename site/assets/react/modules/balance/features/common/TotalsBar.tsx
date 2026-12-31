import type { ReactNode } from 'react';
import { pluralRu } from '@/react/shared/format/plural';
import { cn } from '@/react/shared/lib/cn';
import { abs, formatMinor, withSymbol } from './money';
import { query } from './query';

export interface TotalsBarProps {
    sides: readonly { name: string; amount: bigint; note: string | null }[];
    /** Разница сторон с сервера: равенство решает она, а не показанные суммы. */
    difference: bigint;
    digits: number;
    symbol: string;
    drafts: number;
    /** Черновики считаются по эту дату. */
    date: string;
    children?: ReactNode;
}

/** Итоги сторон, их равенство до копейки и неучтённые черновики. */
export function TotalsBar({ sides, difference, digits, symbol, drafts, date, children }: TotalsBarProps): JSX.Element {
    const money = (minor: bigint): string => withSymbol(formatMinor(minor, digits), symbol);

    return (
        <div className={cn('vf-ac-eq', difference !== 0n && 'is-bad')}>
            <dl>
                {sides.map(({ name, amount, note }) => (
                    <div key={name}>
                        <dt>{name}</dt>
                        <dd>{money(amount)}{note !== null && <small>{note}</small>}</dd>
                    </div>
                ))}
                {difference !== 0n && <div className="is-diff"><dt>Расхождение</dt><dd>{money(abs(difference))}</dd></div>}
            </dl>
            <div className="vf-ac-eq__st">
                <span role="status">
                    <i className={`ti ${difference === 0n ? 'ti-circle-check' : 'ti-alert-triangle'}`} aria-hidden="true" />
                    {difference === 0n ? 'Актив и пассив равны' : difference > 0n ? 'Актив больше пассива' : 'Пассив больше актива'}
                </span>
                {drafts > 0 && <a href={`/balance/journal${query({ status: 'draft', to: date })}`}>{`${drafts} ${pluralRu(drafts, ['черновик не учтён', 'черновика не учтены', 'черновиков не учтены'])}`}</a>}
                {children}
            </div>
        </div>
    );
}
