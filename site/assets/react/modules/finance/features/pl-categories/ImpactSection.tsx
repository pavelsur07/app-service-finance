import type { Impact, Period } from './assistant';

export interface ImpactSectionProps {
    period: Period;
    busy: boolean;
    report: Impact | null;
    error: string | null;
    /** Перед сохранением расчёт обновился: его нужно посмотреть заново. */
    changed: boolean;
    onPeriod: (period: Period) => void;
    onCompare: () => void;
    onClose: () => void;
}

/** «Влияние на ОПиУ»: отчёт до и после правки, без сохранения. */
export function ImpactSection({ period, busy, report, error, changed, onPeriod, onCompare, onClose }: ImpactSectionProps): JSX.Element {
    const month = (key: keyof Period, label: string): JSX.Element => (
        <label>
            {label}
            <input
                type="month"
                className="form-control"
                value={period[key]}
                onChange={(e) => onPeriod({ ...period, [key]: e.target.value })}
                onKeyDown={(e) => {
                    // Enter здесь — проверка, а не сохранение статьи.
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        if (!busy) {
                            onCompare();
                        }
                    }
                }}
            />
        </label>
    );

    return (
        <section className="card-body border-top" aria-label="Влияние на ОПиУ">
            <h3>Влияние на ОПиУ</h3>
            <p className="text-secondary">По всей компании за период до 12 месяцев. Проверка не сохраняет изменения.</p>
            <div className="d-flex flex-wrap gap-2 align-items-end">
                {month('from', 'С месяца')}
                {month('to', 'По месяц')}
                <button type="button" className="btn" disabled={busy} onClick={onCompare}>Проверить влияние</button>
            </div>
            <div role="status" className="mt-2 text-break" data-impact-message>
                {busy && 'Сверяем отчёт…'}
                {error !== null && `Влияние не рассчитано. ${error}`}
                {changed && <strong>Данные изменились. Проверьте обновлённый расчёт перед сохранением. </strong>}
                {report !== null && [
                    report.period,
                    `Поля — ${report.changes.join(', ') || 'без изменений'}`,
                    `Операций статьи за всё время — ${report.operations}`,
                    `Прямые зависимости — ${report.depends.join(', ') || 'нет'}`,
                ].join(' · ')}
            </div>
            {report !== null && (
                <>
                    <div className="table-responsive">
                        <table className="table table-sm">
                            <thead><tr><th scope="col">Статья</th><th scope="col">Было</th><th scope="col">Станет</th><th scope="col">Разница</th></tr></thead>
                            <tbody>
                                {report.rows.map((row, index) => <tr key={index}><td>{row.name}</td><td>{row.before}</td><td>{row.after}</td><td>{row.delta}</td></tr>)}
                            </tbody>
                        </table>
                    </div>
                    <button type="button" className="btn btn-link" onClick={onClose}>Закрыть сравнение</button>
                </>
            )}
        </section>
    );
}
