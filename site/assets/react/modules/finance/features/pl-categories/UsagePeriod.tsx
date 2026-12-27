import { useState } from 'react';
import type { useAudit } from './useAudit';

interface Props {
    audit: ReturnType<typeof useAudit>;
}

export function UsagePeriod({ audit }: Props): JSX.Element {
    const today = new Date();
    const [from, setFrom] = useState(today.getFullYear() + '-01');
    const [to, setTo] = useState(today.getFullYear() + '-' + String(today.getMonth() + 1).padStart(2, '0'));
    return (
        <details className="mb-3">
            <summary>Использование статей и возможная детализация</summary>
            <div className="d-flex flex-wrap gap-2 align-items-end mt-2">
                <label>С месяца<input type="month" className="form-control" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
                <label>По месяц<input type="month" className="form-control" value={to} onChange={(e) => setTo(e.target.value)} /></label>
                <button type="button" className="btn" disabled={!from || !to || from > to}
                    onClick={() => void audit.run(null, false, { from, to })}>Проверить использование</button>
                <span>До 12 месяцев</span>
            </div>
        </details>
    );
}
