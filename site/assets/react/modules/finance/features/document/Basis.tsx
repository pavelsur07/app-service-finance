import { cn } from '@/react/shared/lib/cn';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { fromKopecks, money, plainMoney } from './amounts';
import { ROUTES } from './document.api';
import type { Card } from './document.api';
import { FxRate } from './FxRate';

type CardBasis = NonNullable<Card['basis']>;

export const basisLink = (basis: CardBasis): JSX.Element => <a href={ROUTES.cashOperation(basis.id)}>Операция ДДС от {formatDateRu(basis.date)}</a>;

/** «Основание»: операция ДДС, из которой создан документ. */
export function BasisSection({ card, basis }: { card: Card; basis: CardBasis }): JSX.Element {
    return (
        <section className="card vf-card vf-docform-section" aria-labelledby="doc-section-base">
            <div className="card-header"><h2 className="card-title" id="doc-section-base">Основание</h2></div>
            <div className="card-body">
                <dl className="vf-docform-facts">
                    <div><dt>Источник</dt><dd>{basisLink(basis)}</dd></div>
                    <div><dt>Счёт</dt><dd>{basis.account}</dd></div>
                    <div><dt>Сумма по ДДС</dt><dd>{money(basis.amount, card.currency)}</dd></div>
                    <FxRate card={card} />
                    {card.fx !== null && card.fx.basisRub !== null && <div><dt>Сумма по ДДС в рублях</dt><dd>{money(card.fx.basisRub, 'RUB')}</dd></div>}
                </dl>
                <p className="vf-docform-note">Сумма операций документа не может превышать остаток операции ДДС. Основание здесь не меняется.</p>
            </div>
        </section>
    );
}

export interface ReconciliationProps {
    basis: CardBasis;
    currency: string;
    /** Остаток с учётом несохранённых правок, копейки. */
    rest: number;
    dirty: boolean;
    /** undefined — документ не меняется. */
    onFill?: () => void;
}

/** «Сверка с основанием»: остаток считается на лету, истина — сервер при сохранении. */
export function Reconciliation({ basis, currency, rest, dirty, onFill }: ReconciliationProps): JSX.Element {
    return (
        <section className="card vf-card vf-docform-section" aria-labelledby="doc-section-allocation">
            <div className="card-header"><h2 className="card-title" id="doc-section-allocation">Сверка с основанием</h2></div>
            <div className="card-body">
                <dl className="vf-docform-recon">
                    <div><dt>По ДДС</dt><dd>{plainMoney(basis.amount, currency)}</dd></div>
                    <div><dt>Распределено на документы ОПиУ</dt><dd>{plainMoney(basis.allocated, currency)}</dd></div>
                    <div className="vf-docform-recon__rest"><dt>Остаток</dt><dd className={cn(rest < 0 && 'text-danger')}>{plainMoney(fromKopecks(rest), currency)}</dd></div>
                </dl>
                <div role="status">
                    {rest < 0
                        ? <div className="vf-docform-recon__state vf-docform-recon__state--warn">Операции документа превышают остаток основания. Сохранить нельзя.</div>
                        : <div className="vf-docform-recon__state vf-docform-recon__state--ok"><i className="ti ti-check" aria-hidden="true" /> {rest === 0 ? 'Всё распределено' : 'Остаток можно распределить другими документами'}</div>}
                </div>
                {onFill !== undefined && rest > 0 && <button type="button" className="btn btn-sm w-100 mt-2" onClick={onFill}>Добавить операцию на остаток</button>}
                {dirty && <div className="vf-docform-note mt-2">Остаток пересчитан по несохранённым правкам.</div>}
            </div>
        </section>
    );
}
