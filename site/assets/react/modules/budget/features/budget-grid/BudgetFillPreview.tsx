import { Amount } from '@/react/shared/ui/Amount';
import { formatValue, isZero } from './amount';
import type { BudgetFillResult, BudgetGridRow } from './budget-grid.types';
import { MONTH_FULL, MONTH_SHORT, monthIndex, plural, previewLine, previewTable } from './fill-logic';
import styles from './BudgetGrid.module.css';

const money = (value: string): string => formatValue(value, 'MONEY').whole;
const signedMoney = (value: string): string => (isZero(value) || value.startsWith('-') ? money(value) : `+${money(value)}`);

interface PreviewProps {
    rows: BudgetGridRow[];
    months: string[];
    year: number;
    result: BudgetFillResult;
    fromMonth: boolean;
    factMonth: string;
    targetMonth: string;
}

export function BudgetFillPreview({ result, rows, months, year, fromMonth, factMonth, targetMonth }: PreviewProps): JSX.Element {
    const table = previewTable(result, rows, months);
    const { overwrite } = result;

    return (
        <div className={styles.fillPreview} data-budget-fill-preview>
            {fromMonth && (
                <div className="mb-2">
                    Факт за <b>{MONTH_FULL[monthIndex(factMonth)].toLowerCase()} {factMonth.slice(0, 4)}</b>
                    {' → '}план на <b>{MONTH_FULL[monthIndex(targetMonth)].toLowerCase()} {year}</b>
                </div>
            )}
            <div className="fw-semibold mb-2" role="status">
                {previewLine(result)}
                {result.skipped > 0 ? `. Пропущено ячеек плана продаж и правил: ${result.skipped}` : ''}
            </div>
            {overwrite > 0 && (
                <div className={`alert alert-warning ${styles.fillWarn}`} role="alert">
                    Перезаписать {overwrite} {plural(overwrite, 'заполненную ячейку', 'заполненные ячейки', 'заполненных ячеек')}? Отмены нет — прежние
                    значения видны в ячейках «было …», вернуться можно только кнопкой «Назад».
                </div>
            )}
            {table.rows.length > 0 && (
                <div className={styles.fillTableWrap}>
                    <table className={styles.fillTable} aria-label="Предпросмотр изменений" data-single-month={fromMonth || undefined}>
                        <thead>
                            <tr>
                                <th scope="col">Статья</th>
                                {table.months.map((month) => <th key={month} scope="col">{MONTH_SHORT[monthIndex(month)]}</th>)}
                                <th scope="col" className={styles.fillDeltaCol}>Изменение</th>
                            </tr>
                        </thead>
                        <tbody>
                            {table.rows.map((row) => (
                                <tr key={row.id}>
                                    <th scope="row">{row.name}</th>
                                    {row.cells.map((cell) => (
                                        <td
                                            key={cell.month}
                                            className={cell.amount === null ? styles.fillSame : cell.overwrite ? styles.fillOverwrite : undefined}
                                            data-budget-fill-cell={cell.amount === null ? 'same' : cell.overwrite ? 'overwrite' : 'new'}
                                        >
                                            {cell.amount === null ? (
                                                <>
                                                    <span className={styles.fillNew}>{money(cell.previous)}</span>
                                                    <span className={styles.fillOld}>без изменений</span>
                                                </>
                                            ) : (
                                                <>
                                                    <span className={styles.fillNew}>{fromMonth ? <Amount value={cell.amount} /> : money(cell.amount)}</span>
                                                    {!isZero(cell.previous) && <del className={styles.fillOld}>было {fromMonth ? <Amount value={cell.previous} /> : money(cell.previous)}</del>}
                                                </>
                                            )}
                                        </td>
                                    ))}
                                    <td className={styles.fillDeltaCol}>{fromMonth ? <Amount value={row.delta} signed /> : signedMoney(row.delta)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
