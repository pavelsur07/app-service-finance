import type { ReactNode } from 'react';
import { formatSigned, withSymbol } from '../common/money';
import { differenceText } from './documentForm';
import type { Balance, Rules } from './documentForm';

export interface BalanceBarProps {
    balance: Balance;
    rules: Rules;
    /** Разница — только в форме. */
    withDifference?: boolean;
    /** Кнопка «Подставить разницу». */
    children?: ReactNode;
}

/** Итоги сторон и состояние равенства под строками. */
export function BalanceBar({ balance, rules, withDifference = false, children }: BalanceBarProps): JSX.Element {
    const { asset, passive, difference, started, filled } = balance;
    const money = (value: bigint): string => withSymbol(formatSigned(value, rules.digits), rules.symbol);
    const [state, icon, text] = difference !== 0n
        ? ['is-bad', 'ti-alert-triangle', children === undefined || children === null ? 'Не сходится — измените суммы или добавьте счёт' : 'Не сходится']
        : filled.length === 0 ? ['is-wait', 'ti-circle', 'Укажите счета и суммы']
            : filled.length < started.length ? ['is-wait', 'ti-circle', 'Есть незаполненные строки']
                : ['is-ok', 'ti-circle-check', 'Актив и пассив равны'];

    return (
        <div className="vf-bd-eq">
            <dl>
                <div><dt>Изменение актива</dt><dd>{money(asset)}</dd></div>
                <div><dt>Изменение пассива</dt><dd>{money(passive)}</dd></div>
                {withDifference && <div><dt>Разница</dt><dd>{differenceText(balance, rules)}</dd></div>}
            </dl>
            <div className={`vf-bd-eq__st ${state}`}><span role="status"><i className={`ti ${icon} me-2`} aria-hidden="true" />{text}</span>{children}</div>
        </div>
    );
}
