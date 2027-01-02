import { Modal } from '@/react/shared/ui/Modal';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { countReasons, totalsText } from './queue';
import type { Plan } from './queue.types';
import styles from './Assignment.module.css';

export interface PlanDialogProps {
    plan: Plan;
    oppositeSelected?: boolean;
    busy: boolean;
    /** Ответ не получен: повтор с тем же ключом безопасен. */
    error: string | null;
    onConfirm: () => void;
    onClose: () => void;
}

/** Точный состав назначения до записи: что изменится, что исключено и почему. */
export function PlanDialog({ plan, oppositeSelected, busy, error, onConfirm, onClose }: PlanDialogProps): JSX.Element {
    const reversals = plan.items.filter((item) => item.reversal).length;

    return (
        <Modal title={`Назначить статью «${plan.category.name}»?`} onClose={onClose} busy={busy} scrollable footer={<>
            <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
            <button type="button" className="btn btn-primary" disabled={busy || plan.items.length === 0} onClick={onConfirm}>
                {busy ? 'Назначаю…' : error !== null ? 'Повторить' : `Назначить (${plan.items.length})`}
            </button>
        </>}>
            {error !== null && <div className="alert alert-danger" role="alert">{error}</div>}
            <p>Получат статью: <strong>{plan.items.length}</strong>{plan.totals.length > 0 && <> · {totalsText(plan.totals)}</>}</p>
            {oppositeSelected && !reversals && <div className="alert alert-warning">Среди выбранных есть операции противоположного направления. Проверьте исключения перед подтверждением.</div>}
            {reversals > 0 && <div className="alert alert-warning">Направление обратно направлению статьи: {reversals}. Так разносят возвраты — проверьте, что это они.</div>}
            {plan.excluded.length > 0 && (
                <div className="mb-3">
                    <div>Не изменятся: {plan.excluded.length}</div>
                    <ul className="mb-0">
                        {countReasons(plan.excluded.map((item) => item.message)).map(({ message, count }) => <li key={message}>{message} — {count}</li>)}
                    </ul>
                </div>
            )}
            {plan.items.length > 0 && (
                <details>
                    <summary>Показать операции</summary>
                    <ul className={styles.planRows}>
                        {plan.items.map((item) => (
                            <li key={item.id}>
                                <span>{formatDateRu(item.occurred_at)} · {item.description ?? 'Без назначения платежа'}</span>
                                <span className="vf-num text-nowrap">{totalsText([{ ...item, count: 1 }])}</span>
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </Modal>
    );
}
