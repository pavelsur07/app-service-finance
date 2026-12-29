import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import type { Card } from './document.api';

/** Курс, по которому валютный документ стоит в ОПиУ. */
export function FxRate({ card }: { card: Card }): JSX.Element | null {
    if (card.fx === null) {
        return null;
    }

    return (
        <div>
            <dt>Курс ЦБ на дату оплаты</dt>
            <dd>
                {card.fx.rate === null
                    ? <span className="vf-ops-badge-warn">Нет курса {card.currency} — в ОПиУ сумма не попадёт</span>
                    : <>{formatDecimal(card.fx.rate, 4)} {currencySymbol('RUB')} за 1 {card.currency} {card.fx.rateDate !== null && <span className="vf-sub">установлен {formatDateRu(card.fx.rateDate)}</span>}</>}
            </dd>
        </div>
    );
}
