import type { CashAccount } from './cash.types';
import { optionsText } from './reviewModel';

export interface AccountHintProps {
    row: { suggested: string | null; options: readonly string[]; hint: boolean; broken?: string | boolean | null };
    account: CashAccount | null;
    accounts: readonly CashAccount[];
    onPick: (id: string) => void;
}

/** Подсказка шаблона под полем счёта. Единственный вариант владелец подтверждает сам. */
export function AccountHint({ row, account, accounts, onPick }: AccountHintProps): JSX.Element {
    const only = row.options.length === 1 ? accounts.find(({ id }) => id === row.options[0]) : undefined;
    const text = optionsText({ options: [...row.options] });

    return (
        <>
            {account === null && row.broken !== undefined && row.broken !== null && row.broken !== false && <span className="vf-bk-hint is-bad">Назначенный счёт недоступен — выберите другой</span>}
            {account === null && only !== undefined && <span className="vf-bk-hint"><button type="button" className="vf-bk-link" onClick={() => onPick(only.id)}>Выбрать «{only.name}»</button></span>}
            {account === null && text !== null && <span className="vf-bk-hint">{text}</span>}
            {account !== null && account.id === row.suggested && <span className="vf-bk-hint is-tip">Предложено по шаблону</span>}
            {row.hint && row.options.length > 0 && (account === null || row.options.includes(account.id)) && <span className="vf-bk-hint">Совпадение по названию, проверьте смысл</span>}
        </>
    );
}
