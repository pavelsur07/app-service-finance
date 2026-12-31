import { CategoryNameCell } from '@/react/shared/category-tree/CategoryNameCell';
import type { TreeRow } from '@/react/shared/category-tree/tree';
import { currencySymbol } from '@/react/shared/format/amount';
import { cn } from '@/react/shared/lib/cn';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { formatMinor } from '../common/money';
import { ROUTES } from './accounts.api';
import type { AccountList, AccountRow } from './accounts.types';
import type { AccountNode } from './accountsTree';

export interface AccountsTableProps {
    list: Pick<AccountList, 'currency' | 'digits' | 'permissions'>;
    rows: readonly TreeRow<AccountNode>[];
    /** Дерево раскрыто поиском или архивом: сворачивать нечего. */
    unfolded: boolean;
    onToggle: (id: string) => void;
    onEdit: (account: AccountRow) => void;
    onArchive: (account: AccountRow) => void;
}

const sideName = (type: string): string => (type === 'asset' ? 'Актив' : 'Пассив');

export function AccountsTable({ list, rows, unfolded, onToggle, onEdit, onArchive }: AccountsTableProps): JSX.Element {
    const { currency, digits, permissions } = list;

    return (
        <div className="table-responsive">
            <table className="table card-table table-vcenter vf-cat-table">
                <thead>
                    <tr>
                        <th>Счёт</th>
                        <th className="vf-ac-c-art">Статья</th>
                        <th className="vf-ac-c-code">Код</th>
                        <th className="vf-ac-c-sum">{`Остаток, ${currencySymbol(currency)}`}</th>
                        <th className="vf-cat-act"><span className="visually-hidden">Действия</span></th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => {
                        const { article, account, balance } = row.item;
                        const side = account === null && article.parentId === null ? sideName(article.type) : null;

                        return (
                            <tr key={row.item.id} data-account={account?.id} className={cn('vf-cat-row', account === null && 'is-subtotal', account?.archived && 'is-disabled', row.hit && 'is-hit')}>
                                <CategoryNameCell row={row} searching={unfolded} href={account === null ? null : ROUTES.card(account.id)} countTitle="Счетов внутри" onToggle={() => onToggle(row.item.id)}>
                                    {account?.allowNegative && <span className="vf-cat-tag">минус разрешён</span>}
                                    {side !== null && <div className="small text-secondary vf-ac-sub">{side}</div>}
                                    {account !== null && article.name !== account.name && <div className="small text-secondary vf-ac-sub">{article.name}</div>}
                                </CategoryNameCell>
                                <td className="vf-ac-c-art">{account === null ? side : <a className="vf-ac-art" href={ROUTES.article(article.id)} title={article.path}>{article.name}</a>}</td>
                                <td className="vf-ac-c-code">{account !== null && <code className="vf-cat-code">{account.code}</code>}</td>
                                <td className={cn('vf-ac-c-sum', balance === 0n && 'is-zero')}>{formatMinor(balance, digits)}</td>
                                <td className="vf-cat-act">{account !== null && <RowMenu account={account} permissions={permissions} onEdit={onEdit} onArchive={onArchive} />}</td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

interface RowMenuProps extends Pick<AccountsTableProps, 'onEdit' | 'onArchive'> {
    account: AccountRow;
    permissions: AccountList['permissions'];
}

/** Меню «⋯» счёта; без доступных действий кнопки нет. */
function RowMenu({ account, permissions, onEdit, onArchive }: RowMenuProps): JSX.Element | null {
    const canSetTarget = permissions.prepare && !account.archived;
    if (!canSetTarget && !permissions.manage) {
        return null;
    }

    return (
        <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn vf-ops-icon vf-cat-more" ariaLabel={`Действия: ${account.name}`}>
            {(close) => (
                <>
                    {canSetTarget && <a className="dropdown-item" role="menuitem" href={ROUTES.target(account.id)}><i className="ti ti-target me-2" aria-hidden="true" />Установить остаток</a>}
                    {permissions.manage && !account.archived && <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onEdit(account); }}><i className="ti ti-pencil me-2" aria-hidden="true" />Изменить</button>}
                    {permissions.manage && (
                        <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onArchive(account); }}>
                            <i className="ti ti-archive me-2" aria-hidden="true" />{account.archived ? 'Вернуть из архива…' : 'Архивировать…'}
                        </button>
                    )}
                </>
            )}
        </DropdownMenu>
    );
}
