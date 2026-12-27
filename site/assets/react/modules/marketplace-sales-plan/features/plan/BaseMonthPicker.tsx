import { useId, useState } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { errorText } from '@/react/shared/ui/Notice';
import { count, money } from '../../shared/format';
import type { BaseMonth, MonthValues, PlanListing } from './plan.types';
import { prefill } from './planEdit';

export interface BaseMonthPickerProps {
    /** Месяц плана, ГГГГ-ММ. */
    month: string;
    bases: PlanListing['bases'];
    disabled: boolean;
    /** Факт загружается: запись ждёт подстановки, иначе ушли бы прежние значения. */
    busy: boolean;
    setBusy: (busy: boolean) => void;
    load: (base: string) => Promise<BaseMonth>;
    onPrefill: (values: MonthValues) => void;
}

/** «По месяцу-основе»: факт прошлого месяца — в поля месяца; ничего не записывает. */
export function BaseMonthPicker({ month, bases, disabled, busy, setBusy, load, onPrefill }: BaseMonthPickerProps): JSX.Element {
    const id = useId();
    const [selected, setSelected] = useState(bases[0]?.month ?? '');
    const [base, setBase] = useState<BaseMonth | null>(null);
    const [failure, setFailure] = useState<string | null>(null);
    const apply = (): void => {
        setBusy(true);
        setFailure(null);
        setBase(null);
        load(selected).then((found) => {
            setBase(found);
            const values = prefill(found);
            if (values !== null) {
                onPrefill(values);
            }
        }, (e: unknown) => setFailure(errorText(e))).finally(() => setBusy(false));
    };

    return (
        <>
            <div className="d-flex gap-2 align-items-end">
                <div className="flex-fill">
                    <label className="form-label" htmlFor={id}>По месяцу-основе</label>
                    <select className="form-select" id={id} value={selected} disabled={disabled || busy} onChange={(event) => setSelected(event.target.value)}>
                        {bases.map((item) => <option key={item.month} value={item.month}>{item.label}</option>)}
                    </select>
                </div>
                <button type="button" className="btn" disabled={disabled || busy || selected === ''} onClick={apply}>Подставить</button>
            </div>
            {failure !== null && <div className="alert alert-danger mb-0" role="alert"><div>{failure}</div></div>}
            {base !== null && (
                <>
                    {base.qty > 0 ? (
                        <div className="alert alert-info mb-0" role="status">
                            <div>
                                Подставлен факт за {base.label}: {count(base.qty)} шт, ср. чек, ₽: {money(base.check, 2)}.
                                Себестоимость ед. — цена листинга на {formatDateRu(`${month}-01`)}{base.unit_cost === null && ': цены нет, при раскладке — 0'}.
                                Ничего не записано: проверьте и нажмите «Разложить по дням».
                            </div>
                        </div>
                    ) : (
                        <div className="alert alert-secondary mb-0" role="status"><div>За {base.label} продаж нет — подставлять нечего, поля не изменены.</div></div>
                    )}
                    {base.maturing && <div className="alert alert-warning mb-0"><div>Факт за {base.label} ещё дозревает: заказы последних 30 дней ещё выкупают, продажи занижены.</div></div>}
                    {base.incomplete && <div className="alert alert-warning mb-0"><div>Факт за {base.label} неполный: часть дней раньше начала данных маркетплейса или ещё не загружена.</div></div>}
                </>
            )}
        </>
    );
}
