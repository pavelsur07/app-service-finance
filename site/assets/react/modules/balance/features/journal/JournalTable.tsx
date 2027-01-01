import { currencySymbol } from '@/react/shared/format/amount';
import { cn } from '@/react/shared/lib/cn';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { isReversible } from '../common/isReversible';
import { formatMinor } from '../common/money';
import { PAGES } from '../document/document.api';
import { KINDS } from '../document/documentForm';
import type { JournalPageProps, JournalRow } from './journal.types';

export interface JournalTableProps extends Pick<JournalPageProps, 'currency' | 'digits' | 'permissions'> {
    items: readonly JournalRow[];
    onDelete: (row: JournalRow) => void;
}

const SHOWN_ACCOUNTS = 3;

/** «Сторно к документу № 41 · из ДДС». */
export const kindText = (row: Pick<JournalRow, 'kind' | 'original' | 'fromCash' | 'fromAccrual'>): string =>
    `${KINDS[row.kind]}${row.original === null ? '' : ` к документу № ${row.original.number}`}${row.fromCash ? ' · из ДДС' : row.fromAccrual ? ' · из ОПиУ' : ''}`;

export function JournalTable({ items, currency, digits, permissions, onDelete }: JournalTableProps): JSX.Element {
    return (
        <table className="table card-table vf-bj-table">
            <thead>
                <tr>
                    <th className="vf-bj-c-no">Документ</th>
                    <th className="vf-bj-c-why">Основание</th>
                    <th className="vf-bj-c-acc">Счета</th>
                    <th className="vf-bj-c-sum text-end">{`Сумма, ${currencySymbol(currency)}`}</th>
                    <th className="vf-bj-c-st">Статус</th>
                    <th className="vf-bj-c-au">Автор</th>
                    <th className="vf-dl-act"><span className="visually-hidden">Действия</span></th>
                </tr>
            </thead>
            <tbody>
                {items.map((row) => (
                    <tr key={row.id} data-document={row.id} className={cn('vf-bj-row', row.reversed && 'is-off')}>
                        <td className="vf-bj-c-no"><a className="vf-bj-no" href={PAGES.document(row.id)}>{`№ ${row.number}`}</a><div className="vf-bj-sub">{formatDateRu(row.date)}</div></td>
                        <td className="vf-bj-c-why">
                            {row.reason.trim() === '' ? <span className="vf-bj-reason text-secondary">Без основания</span> : <span className="vf-bj-reason" title={row.reason}>{row.reason}</span>}
                            <div className="vf-bj-sub">{kindText(row)}</div>
                        </td>
                        <td className="vf-bj-c-acc"><Accounts row={row} /></td>
                        <td className="vf-bj-c-sum text-end vf-num">
                            <span className="vf-bj-sum">{row.amount === null ? '—' : formatMinor(BigInt(row.amount), digits)}</span>
                            {row.uneven && <div className="vf-bj-warn"><i className="ti ti-alert-triangle" aria-hidden="true" />не сходится</div>}
                        </td>
                        <td className="vf-bj-c-st"><Status row={row} /></td>
                        <td className="vf-bj-c-au">{row.author}</td>
                        <td className="vf-dl-act"><RowMenu row={row} permissions={permissions} onDelete={onDelete} /></td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

/** До трёх строк; больше — две и «и ещё N». */
function Accounts({ row }: { row: JournalRow }): JSX.Element {
    const shown = row.accounts.slice(0, row.lines > SHOWN_ACCOUNTS ? SHOWN_ACCOUNTS - 1 : SHOWN_ACCOUNTS);

    return (
        <>
            {shown.map((account, index) => (
                <div key={index} className="vf-bj-acc">
                    <span aria-label={account.direction === 'increase' ? 'увеличение' : 'уменьшение'} role="img">{account.direction === 'increase' ? '+' : '−'}</span>
                    <span title={account.name}>{account.name}</span>
                </div>
            ))}
            {row.lines > shown.length && <div className="vf-bj-sub">{`и ещё ${row.lines - shown.length}`}</div>}
        </>
    );
}

function Status({ row }: { row: JournalRow }): JSX.Element {
    if (row.status === 'draft') {
        return <span className="badge vf-status bg-secondary-lt">Черновик</span>;
    }
    if (!row.reversed) {
        return <span className="badge vf-status bg-green-lt">Проведён</span>;
    }

    return (
        <>
            <span className="badge vf-status bg-yellow-lt">Сторнирован</span>
            {row.reversal !== null && <div className="vf-bj-sub">{`документом № ${row.reversal.number}`}</div>}
        </>
    );
}

function RowMenu({ row, permissions, onDelete }: Pick<JournalTableProps, 'permissions' | 'onDelete'> & { row: JournalRow }): JSX.Element {
    const editable = row.status === 'draft' && permissions.prepare;
    const link = (href: string, icon: string, text: string): JSX.Element => <a className="dropdown-item" role="menuitem" href={href}><i className={`ti ${icon} me-2`} aria-hidden="true" />{text}</a>;

    return (
        <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn vf-ops-icon vf-cat-more" ariaLabel={`Действия: документ № ${row.number}`}>
            {(close) => (
                <>
                    {editable ? link(PAGES.document(row.id), 'ti-pencil', 'Продолжить') : link(PAGES.document(row.id), 'ti-external-link', 'Открыть')}
                    {row.cashSource !== null && link(PAGES.cash(row.cashSource), 'ti-arrows-exchange', 'Источник ДДС')}
                    {row.accrualSource !== null && link(PAGES.profitDocument(row.accrualSource), 'ti-file-invoice', 'Документ ОПиУ')}
                    {isReversible(row, permissions.post) && link(PAGES.reverse(row.id), 'ti-arrow-back-up', 'Оформить сторно…')}
                    {link(PAGES.history(row.id), 'ti-history', 'История документа')}
                    {editable && <button type="button" className="dropdown-item text-danger" role="menuitem" onClick={() => { close(); onDelete(row); }}><i className="ti ti-trash me-2" aria-hidden="true" />Удалить черновик…</button>}
                </>
            )}
        </DropdownMenu>
    );
}
