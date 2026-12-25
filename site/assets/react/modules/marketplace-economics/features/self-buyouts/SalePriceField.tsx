import { useEffect, useState } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { Amount } from '@/react/shared/ui/Amount';
import { parseRub, priceHint, priceInput } from './selfBuyouts';
import type { SelfBuyoutSale } from './self-buyouts.types';

export interface SalePriceFieldProps {
    /** Товар и день, продажи которых предложить; товар не выбран — null. */
    listingId: string | null;
    date: string;
    value: string;
    error: string | undefined;
    onChange: (value: string) => void;
    load: (listingId: string, date: string, signal: AbortSignal) => Promise<SelfBuyoutSale[]>;
}

/** Цена продажи отметки: поле и продажи этого дня, из которых её можно выбрать. */
export function SalePriceField({ listingId, date, value, error, onChange, load }: SalePriceFieldProps): JSX.Element {
    const [sales, setSales] = useState<SelfBuyoutSale[] | null>(null);
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        setSales(null);
        setFailed(false);
        if (listingId === null || !/^\d{4}-\d{2}-\d{2}$/.test(date)) {
            return undefined;
        }
        const controller = new AbortController();
        load(listingId, date, controller.signal).then(setSales, () => {
            if (!controller.signal.aborted) {
                setFailed(true);
            }
        });

        return () => controller.abort();
    }, [listingId, date, load]);
    const hint = failed ? { text: 'Не удалось загрузить продажи этого дня: цену можно ввести вручную.', warn: true } : priceHint(sales, value);

    return (
        <div className="mb-3">
            <label className="form-label" htmlFor="self-buyout-price">Цена продажи за штуку, ₽</label>
            <input
                id="self-buyout-price"
                type="text"
                inputMode="decimal"
                className={cn('form-control', error !== undefined && 'is-invalid')}
                placeholder="средняя за день"
                aria-describedby="self-buyout-price-hint"
                value={value}
                onChange={(event) => onChange(event.target.value)}
            />
            {error !== undefined && <div className="invalid-feedback">{error}</div>}
            <div id="self-buyout-price-hint" className={hint.warn ? 'small mt-1 text-warning' : 'form-hint'} role="status">{hint.text}</div>
            {sales !== null && sales.length > 0 && (
                <div className="list-group mt-2" role="group" aria-label="Продажи этого дня">
                    {sales.map((sale) => {
                        const active = parseRub(value) === sale.price;

                        return (
                            <button
                                key={sale.price}
                                type="button"
                                aria-pressed={active}
                                className={cn('list-group-item list-group-item-action py-2', active && 'active')}
                                onClick={() => onChange(active ? '' : priceInput(sale.price))}
                            >
                                <Amount value={sale.price} /> ₽
                                <span className="text-secondary small"> · покупатель заплатил <Amount value={sale.buyer_price} /> ₽ · {sale.quantity} шт.</span>
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
