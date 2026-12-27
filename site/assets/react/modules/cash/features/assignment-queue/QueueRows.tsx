import { Amount } from '@/react/shared/ui/Amount';
import { currencySymbol } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { useResource } from '@/react/shared/lib/useResource';
import { ROUTES } from '../transactions-list/transactions.api';
import { isSelectable } from './queue';
import type { Selection } from './queue';
import type { QueuePage, QueueRow } from './queue.types';
import styles from './Assignment.module.css';

export interface QueueRowsProps {
    rows: readonly QueueRow[];
    canWrite: boolean;
    selection: Selection;
    openFrom: string | null;
    onToggle: (rows: readonly QueueRow[], checked: boolean) => void;
}

function RowState({ row, openFrom }: { row: QueueRow; openFrom: string | null }): JSX.Element {
    if (row.status === 'locked') {
        return <span><i className="ti ti-lock me-1" aria-hidden="true" />Период закрыт{openFrom !== null && `, открыт с ${formatDateRu(openFrom)}`}</span>;
    }
    if (row.status === 'parts') {
        return <a href={ROUTES.splits(row.id)}>Разбита на части — разнесите остаток</a>;
    }
    if (row.status === 'document') {
        return <span>Есть документ ОПиУ — сначала проверьте его в карточке операции</span>;
    }
    if (row.suggestions.length === 0) {
        return <span>{row.processing ? 'ИИ подбирает статью…' : 'Предложений нет'}</span>;
    }

    return (
        <span>
            {row.conflict && 'Варианты: '}
            {row.suggestions.map((s) => `${s.category_name} (${s.source === 'rule' ? `правило «${s.name ?? ''}»` : `ИИ${s.confidence_percent === null ? '' : `, ${s.confidence_percent}%`}`})`).join(' · ')}
        </span>
    );
}

/** Операции списком; недоступные видны с причиной, но не выбираются. */
export function QueueRows({ rows, canWrite, selection, openFrom, onToggle }: QueueRowsProps): JSX.Element {
    return (
        <ul className={styles.rows}>
            {rows.map((row) => (
                <li key={row.id}>
                    {canWrite && (
                        <input
                            type="checkbox"
                            className="form-check-input m-0"
                            aria-label={`Выбрать операцию ${formatDateRu(row.occurred_at)}, ${row.open_amount} ${row.currency}`}
                            checked={selection.has(row.id)}
                            disabled={!isSelectable(row)}
                            onChange={(event) => onToggle([row], event.target.checked)}
                        />
                    )}
                    <div className={styles.text}>
                        <a href={ROUTES.edit(row.id)}>{row.description ?? 'Без назначения платежа'}</a>
                        <div className={styles.sub}>{[formatDateRu(row.occurred_at), row.account.name, row.counterparty?.name, row.project_name].filter(Boolean).join(' · ')}</div>
                        <div className={styles.sub}><RowState row={row} openFrom={openFrom} /></div>
                    </div>
                    <Amount value={row.open_amount} income={row.direction === 'INFLOW'} negate={row.direction === 'OUTFLOW'} signed currency={currencySymbol(row.currency)} />
                </li>
            ))}
        </ul>
    );
}

/** Строки раскрытой группы. */
export function GroupRows({ url, ...rest }: Omit<QueueRowsProps, 'rows'> & { url: string }): JSX.Element {
    const { data, error, reload } = useResource<QueuePage>(url);
    if (error !== null) {
        return <div className="alert alert-danger m-2" role="alert">{error} <button type="button" className="btn btn-sm" onClick={reload}>Повторить</button></div>;
    }
    if (data === null) {
        return <div className={styles.note} role="status">Загружаю операции…</div>;
    }

    if (data.rows.length === 0) {
        return <div className={styles.note} role="status">Операций здесь больше нет. Обновите страницу.</div>;
    }

    return (
        <>
            <QueueRows {...rest} rows={data.rows} />
            {data.total > data.rows.length && <div className={styles.note}>Показаны первые {data.rows.length} из {data.total}. Остальные — в виде «Операции».</div>}
        </>
    );
}
