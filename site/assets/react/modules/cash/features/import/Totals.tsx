/** Итоги импорта: подпись и число. */
export function Totals({ rows }: { rows: readonly (readonly [string, number | string])[] }): JSX.Element {
    return (
        <dl className="card-body row mb-0">
            {rows.map(([label, value]) => (
                <div key={label} className="col-12 col-md-6 d-flex justify-content-between gap-3 py-1">
                    <dt className="fw-normal">{label}</dt>
                    <dd className="mb-0 fw-semibold text-nowrap">{value}</dd>
                </div>
            ))}
        </dl>
    );
}
