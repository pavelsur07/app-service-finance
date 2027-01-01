import { useId, useState } from 'react';
import { FieldError } from '@/react/shared/ui/FieldError';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import { startMonths } from './accrualModel';
import type { AccrualView } from './cash.types';
import { number } from './reviewModel';

export interface AccrualStartDialogProps {
    view: AccrualView;
    today: string;
    /** Сохранённых правил без счёта. */
    empty: number;
    /** Месяц `ГГГГ-ММ`; ошибка остаётся в окне. */
    onStart: (month: string) => Promise<void>;
    onClose: () => void;
}

/** «Включить начисления»: месяц начала и что проверить до него. */
export function AccrualStartDialog({ view, today, empty, onStart, onClose }: AccrualStartDialogProps): JSX.Element {
    const id = useId();
    const { min, max, value } = startMonths(view, today);
    const [month, setMonth] = useState(value);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const valid = /^\d{4}-\d{2}$/.test(month) && month >= min && month <= max;
    const start = (): void => {
        setBusy(true);
        setError(null);
        onStart(month).then(onClose, (e: unknown) => {
            setBusy(false);
            setError(errorText(e));
        });
    };

    return (
        <Modal
            title="Включить начисления?"
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="button" className="btn btn-primary" disabled={busy || !valid} onClick={start}>{busy ? 'Включаю…' : 'Включить'}</button>
                </>
            }
        >
            <label className="form-label" htmlFor={id}>Начислять документы с месяца</label>
            <input id={id} type="month" className="form-control" min={min} max={max} value={month} disabled={busy} onChange={(event) => setMonth(event.target.value)} data-autofocus />
            {!valid && <FieldError role="alert">Выберите месяц от начала учёта до текущего.</FieldError>}
            <ul className="mt-3 mb-0">
                <li>Если за этот месяц прибыль уже внесена в баланс вручную, выберите следующий: иначе она учтётся дважды.</li>
                <li>Долги на начало месяца — зарплата, налоги, услуги, расчёты с площадками — должны быть в балансе.</li>
                {empty > 0 && <li>Без счёта правил: {number(empty)}. Документы с такими статьями останутся на разборе.</li>}
            </ul>
            {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{error}</div>}
        </Modal>
    );
}
