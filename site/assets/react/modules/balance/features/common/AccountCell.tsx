import { ReferenceCell } from '@/react/shared/reference-picker';
import { accountItems, type PickAccount } from './accountItems';

export interface AccountCellProps {
    accounts: readonly PickAccount[];
    /** Выбранный счёт; null — не выбран. */
    account: PickAccount | null;
    /** Подпись, когда счёт не выбран. */
    placeholder?: string;
    /** Счета других строк: повторить счёт нельзя. */
    taken?: ReadonlySet<string>;
    /** Счета, которые стоят первыми под заголовком «Подходят по шаблону». */
    recommended?: readonly string[];
    /** Действия над списком: «Создать счёт „…“ и связать». */
    actions?: readonly { label: string; run: () => void }[];
    /** «строка 2» — для экранного диктора. */
    label: string;
    invalid?: boolean;
    describedBy?: string;
    /** Остаток справа; у начальных остатков его нет. */
    balance?: { digits: number; symbol: string };
    autoOpen?: boolean;
    disabled?: boolean;
    onSelect: (id: string) => void;
    /** Ссылка «Новый счёт»: открывается в новой вкладке. */
    create?: { href: string; onOpen: () => void };
}

export function AccountCell({
    accounts,
    account,
    placeholder = 'Выберите счёт',
    taken = new Set(),
    recommended,
    actions,
    label,
    invalid,
    describedBy,
    balance,
    autoOpen,
    disabled,
    onSelect,
    create,
}: AccountCellProps): JSX.Element {
    const title = account ? account.name + (account.archived ? ' — в архиве' : '') : placeholder;
    return (
        <ReferenceCell
            tree
            dictionary="balanceAccounts"
            items={accountItems(accounts, taken, balance)}
            value={account?.id}
            label={title}
            dialogLabel="Выбор счёта"
            buttonProps={{
                'aria-label': 'Счёт, ' + label + ': ' + title,
                'aria-invalid': invalid,
                'aria-describedby': describedBy,
            }}
            recommended={recommended}
            actions={actions}
            disabled={disabled}
            autoOpen={autoOpen}
            onChange={onSelect}
        >
            {create && (
                <a className="btn btn-link" href={create.href} target="_blank" rel="noopener" onClick={create.onOpen}>
                    Новый счёт в новой вкладке
                </a>
            )}
        </ReferenceCell>
    );
}
