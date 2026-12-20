import { label, money } from './calendar';
import type { Gap } from './calendar';
import type { Projection, Review } from './monthFill';
function gapText(gap: Gap, code: string): string {
    return 'с ' + label(gap.start) + ' · ' + money(gap.worst.amount, code) + ' (' + label(gap.worst.date) + ')';
}
interface GapsProps {
    value: Projection;
}
function Gaps({ value }: GapsProps): JSX.Element {
    return (
        <div className="vf-cal-shortfalls">
            <div>Компания · {value.gap ? gapText(value.gap, 'RUB') : 'без разрыва'}</div>
            {Object.entries(value.currencyGaps).map(([code, gap]) => (
                <div key={code}>
                    {code} · {gapText(gap, code)}
                </div>
            ))}
            {Object.entries(value.accountGaps).map(([id, gap]) => {
                const a = value.accountClosing[id];
                return (
                    <div key={id}>
                        {a?.name ?? 'Счёт'} · {gapText(gap, a?.currency ?? '')}
                    </div>
                );
            })}
            {value.excluded.length > 0 && (
                <div className="text-danger">Неполная оценка. Нет курса для {value.excluded.join(', ')}</div>
            )}
        </div>
    );
}
interface FillForecastProps {
    review: Review;
}
export function FillForecast({ review }: FillForecastProps): JSX.Element {
    const { before, after } = review;
    const fields = { opening: 'Начало', inflow: 'Поступит', outflow: 'Спишется', closing: 'Конец' };
    return (
        <>
            <h3>Прогноз компании в рублях</h3>
            <table className="vf-cal-comparison">
                <thead>
                    <tr>
                        <th>Остатки и обороты</th>
                        <th>До</th>
                        <th>После</th>
                    </tr>
                </thead>
                <tbody>
                    {(Object.keys(fields) as (keyof typeof fields)[]).map((field) => (
                        <tr key={field}>
                            <td>{fields[field]}</td>
                            <td>{money(before[field])}</td>
                            <td>{money(after[field])}</td>
                        </tr>
                    ))}
                    <tr>
                        <td>Минимум</td>
                        {[before, after].map((p, i) => (
                            <td key={i}>
                                {money(p.minimum.amount)}
                                <small className="d-block">{label(p.minimum.date)}</small>
                            </td>
                        ))}
                    </tr>
                </tbody>
            </table>
            <h3>Остатки на конец месяца</h3>
            <table className="vf-cal-comparison">
                <thead>
                    <tr>
                        <th>Валюта и счёт</th>
                        <th>До</th>
                        <th>После</th>
                    </tr>
                </thead>
                <tbody>
                    {Object.entries(after.currencyClosing).map(([code, closing]) => (
                        <tr key={code}>
                            <th scope="row">{code}</th>
                            <td>{money(before.currencyClosing[code] ?? '0', code)}</td>
                            <td>{money(closing, code)}</td>
                        </tr>
                    ))}
                    {Object.entries(after.accountClosing).map(([id, a]) => (
                        <tr key={id}>
                            <td>{a.name}</td>
                            <td>{money(before.accountClosing[id].amount, a.currency)}</td>
                            <td>{money(a.amount, a.currency)}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
            <small>Платежи без счёта входят в итог по валюте.</small>
            <h3>Первые кассовые разрывы</h3>
            <div className="vf-cal-compare">
                <div>
                    <b>До</b>
                    <Gaps value={before} />
                </div>
                <div>
                    <b>После</b>
                    <Gaps value={after} />
                </div>
            </div>
        </>
    );
}
