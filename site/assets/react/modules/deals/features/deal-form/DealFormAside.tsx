import { Amount } from '@/react/shared/ui/Amount';
import { pluralRu } from '@/react/shared/format/plural';
import { percent, positions } from '../common/metrics';
import { STATUS_CLASS } from '../common/status';
import { optionLabel } from '../deals-list/filters';
import { totals } from './form';
import type { DealFormProps } from './DealFormWidget';

interface Props extends Pick<DealFormProps, 'card' | 'statuses'> {
    sum: ReturnType<typeof totals>;
    chargeCount: number;
    back: string;
}

export function DealFormAside({ card, statuses, sum, chargeCount, back }: Props): JSX.Element {
    return (
        <aside className="vf-docform-aside">
            <section className="card vf-docform-section">
                <div className="card-header">
                    <h2 className="card-title">{card ? 'Сделка' : 'Что дальше'}</h2>
                    {card && (
                        <span className={'ms-auto badge ' + STATUS_CLASS[card.status]}>
                            {optionLabel(statuses, card.status)}
                        </span>
                    )}
                </div>
                <div className="card-body">
                    {card ? (
                        <>
                            <dl className="vf-df-facts">
                                <div>
                                    <dt>Номер</dt>
                                    <dd className="vf-df-mono">{card.number}</dd>
                                </div>
                                <div>
                                    <dt>Сумма, ₽</dt>
                                    <dd>
                                        <Amount value={card.total_amount} />
                                    </dd>
                                </div>
                                <div>
                                    <dt>Прямые расходы, ₽</dt>
                                    <dd>
                                        <Amount value={sum.cost} />
                                    </dd>
                                </div>
                                <div>
                                    <dt>Маржа, ₽</dt>
                                    <dd className={Number(sum.margin) < 0 ? 'is-neg' : ''}>
                                        <Amount value={sum.margin} />
                                        <span className="vf-dl-tot__pct">
                                            {percent(sum.margin, card.total_amount)}
                                        </span>
                                    </dd>
                                </div>
                            </dl>
                            <p className="vf-df-note">
                                {positions(card.items.length)} · {chargeCount}{' '}
                                {pluralRu(chargeCount, ['расход', 'расхода', 'расходов'])}. Позиции и оплаты
                                меняются в карточке сделки.
                            </p>
                            <a className="btn w-100" href={back}>
                                Открыть карточку сделки
                            </a>
                        </>
                    ) : (
                        <ol className="vf-df-steps">
                            {[
                                ['Создайте сделку', 'Она сохранится черновиком и не попадёт в отчёты.'],
                                ['Добавьте позиции', 'Товары, услуги, работы — из них считается сумма.'],
                                ['Добавьте прямые расходы', 'Доставка, монтаж, субподряд — и станет видна маржа.'],
                                ['Подтвердите сделку', 'После этого она попадёт в ОПиУ и реестр оплат.'],
                            ].map(([label, hint], i) => (
                                <li className={i === 0 ? 'is-now' : ''} key={label}>
                                    <b>{label}</b>
                                    <span>{hint}</span>
                                </li>
                            ))}
                        </ol>
                    )}
                </div>
            </section>
        </aside>
    );
}
