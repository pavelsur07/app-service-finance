import { formatDateRu } from '@/react/shared/period/periodPresets';
import type { Period } from './periods';

/** Начальных остатков ещё нет. */
export function NotStarted({ canManage }: { canManage: boolean }): JSX.Element {
    return (
        <div className="vf-br-start">
            <h2>Учёт ещё не начат</h2>
            <p>Движения появятся после начальных остатков и первых проведённых документов.</p>
            {canManage && <a className="btn btn-primary" href="/balance/setup">Настроить учёт</a>}
        </div>
    );
}

/** Весь период раньше начала учёта. */
export function BeforeStart({ startDate, today, onPick }: { startDate: string; today: string; onPick: (period: Period) => void }): JSX.Element {
    return (
        <div className="vf-br-start">
            <h2>В этом периоде учёт ещё не вёлся</h2>
            <p>{`Он ведётся с ${formatDateRu(startDate)}. Выберите более поздний период.`}</p>
            {startDate <= today && <button type="button" className="btn" onClick={() => onPick({ from: startDate, to: today })}>Показать с начала учёта</button>}
        </div>
    );
}

/** Период начинается раньше учёта: начало сдвинуто. */
export function ClippedStart({ from, effectiveFrom, text }: { from: string; effectiveFrom: string; text: string }): JSX.Element | null {
    return from === effectiveFrom ? null : (
        <div className="vf-br-hint"><i className="ti ti-info-circle" aria-hidden="true" /><span>{`Учёт ведётся с ${formatDateRu(effectiveFrom)}, поэтому ${text} на эту дату.`}</span></div>
    );
}
