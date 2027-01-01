import { FieldError } from '@/react/shared/ui/FieldError';
import { useCallback, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { cn } from '@/react/shared/lib/cn';
import { Modal } from '@/react/shared/ui/Modal';
import { SalePriceField } from './SalePriceField';
import { day } from './format';
import { PURPOSES, listingTitle, validateForm } from './selfBuyouts';
import type { FormErrors, FormValues } from './selfBuyouts';
import type { SaveItem, SelfBuyoutListing, SelfBuyoutPurpose, SelfBuyoutSale } from './self-buyouts.types';

export interface SelfBuyoutFormModalProps {
    initial: FormValues;
    /** Правка: товар и дата — ключ отметки, не меняются. */
    editing: boolean;
    today: string;
    channelLabels: Readonly<Record<string, string>>;
    searchListings: (query: string, signal: AbortSignal) => Promise<SelfBuyoutListing[]>;
    loadSales: (listingId: string, date: string, signal: AbortSignal) => Promise<SelfBuyoutSale[]>;
    onSave: (items: SaveItem[]) => Promise<void>;
    onClose: () => void;
}

/** Отметка «N штук товара в дату»: добавить или поправить штуки, цену продажи и вознаграждение. */
export function SelfBuyoutFormModal({ initial, editing, today, channelLabels, searchListings, loadSales, onSave, onClose }: SelfBuyoutFormModalProps): JSX.Element {
    const [values, setValues] = useState<FormValues>(initial);
    const [errors, setErrors] = useState<FormErrors>({});
    const [failure, setFailure] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [picking, setPicking] = useState(initial.listing === null);
    const found = useRef(new Map<string, SelfBuyoutListing>());
    const set = (patch: Partial<FormValues>): void => setValues((current) => ({ ...current, ...patch }));
    const load = useCallback(async (query: string, signal: AbortSignal): Promise<PickerItem[]> => {
        const listings = await searchListings(query, signal);
        listings.forEach((listing) => found.current.set(listing.id, listing));

        return listings.map((listing) => {
            const { title, meta } = listingTitle(listing, channelLabels);

            return { id: listing.id, label: title, hint: meta };
        });
    }, [searchListings, channelLabels]);
    const selected = listingTitle(values.listing, channelLabels);

    const submit = (): void => {
        const { errors: next, item } = validateForm(values, today);
        setErrors(next);
        setFailure(null);
        if (item === null) {
            return;
        }
        setBusy(true);
        onSave([item]).then(onClose, (e: unknown) => {
            setFailure(e instanceof ApiError ? e.message : 'Не удалось записать отметку.');
            setBusy(false);
        });
    };

    return (
        <Modal
            title={editing ? 'Изменить самовыкуп' : 'Добавить самовыкуп'}
            onClose={onClose}
            busy={busy}
            footer={(
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="submit" form="self-buyout-form" className="btn btn-primary" disabled={busy}>{busy ? 'Сохраняем…' : 'Сохранить'}</button>
                </>
            )}
        >
            <form id="self-buyout-form" noValidate onSubmit={(event) => { event.preventDefault(); submit(); }}>
                {failure !== null && <div className="alert alert-danger" role="alert">{failure}</div>}
                <div className="mb-3">
                    <span className="form-label">Товар</span>
                    {editing || !picking ? (
                        <div className="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div>{selected.title}</div>
                                {selected.meta !== '' && <div className="text-secondary small">{selected.meta}</div>}
                            </div>
                            {!editing && <button type="button" className="btn btn-sm" onClick={() => setPicking(true)}>Другой товар</button>}
                        </div>
                    ) : (
                        <div className={cn('border rounded', errors.listing !== undefined && 'border-danger')}>
                            <ListPicker
                                items={[]}
                                selectedId={values.listing?.id ?? ''}
                                onSelect={(item) => {
                                    const listing = item === null ? undefined : found.current.get(item.id);
                                    if (listing !== undefined) {
                                        set({ listing });
                                        setPicking(false);
                                    }
                                }}
                                search={{
                                    placeholder: 'SKU, артикул или название',
                                    ariaLabel: 'Поиск товара',
                                    emptyText: 'Товар не найден среди активных.',
                                    hint: 'Введите хотя бы 2 символа.',
                                    load,
                                }}
                            />
                        </div>
                    )}
                    {errors.listing !== undefined && <FieldError>{errors.listing}</FieldError>}
                </div>
                <div className="row">
                    <div className="col-sm-6 mb-3">
                        <label className="form-label" htmlFor="self-buyout-date">Дата выкупа</label>
                        {editing ? (
                            <div id="self-buyout-date">{day(values.date)}</div>
                        ) : (
                            <input
                                id="self-buyout-date"
                                type="date"
                                className={cn('form-control', errors.date !== undefined && 'is-invalid')}
                                max={today}
                                value={values.date}
                                onChange={(event) => set({ date: event.target.value })}
                            />
                        )}
                        {errors.date !== undefined
                            ? <div className="invalid-feedback">{errors.date}</div>
                            : !editing && <div className="form-hint">Отметка за этот товар и день с той же целью и той же ценой или без цены заменится этой.</div>}
                    </div>
                    <div className="col-sm-6 mb-3">
                        <label className="form-label" htmlFor="self-buyout-qty">Штук</label>
                        <input
                            id="self-buyout-qty"
                            type="text"
                            inputMode="numeric"
                            className={cn('form-control', errors.quantity !== undefined && 'is-invalid')}
                            value={values.quantity}
                            onChange={(event) => set({ quantity: event.target.value })}
                        />
                        {errors.quantity !== undefined && <div className="invalid-feedback">{errors.quantity}</div>}
                    </div>
                </div>
                <div className="mb-3">
                    <label className="form-label" htmlFor="self-buyout-purpose">Цель</label>
                    <select
                        id="self-buyout-purpose"
                        className="form-select"
                        value={values.purpose}
                        onChange={(event) => set({ purpose: event.target.value as SelfBuyoutPurpose })}
                    >
                        {Object.entries(PURPOSES).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                    </select>
                    <div className="form-hint">
                        {values.purpose === 'promotion'
                            ? 'Расходы на выкуп войдут в продвижение и ДРР.'
                            : 'Выкуп, чтобы забрать свой товар с маркетплейса: расходы уменьшат прибыль, но не войдут в продвижение и ДРР.'}
                    </div>
                </div>
                <SalePriceField
                    listingId={values.listing?.id ?? null}
                    date={values.date}
                    value={values.salePrice}
                    error={errors.salePrice}
                    onChange={(salePrice) => set({ salePrice })}
                    load={loadSales}
                />
                <div className="mb-3">
                    <label className="form-label" htmlFor="self-buyout-fee">Вознаграждение агента, ₽</label>
                    <input
                        id="self-buyout-fee"
                        type="text"
                        inputMode="decimal"
                        className={cn('form-control', errors.agentFee !== undefined && 'is-invalid')}
                        placeholder="0"
                        value={values.agentFee}
                        onChange={(event) => set({ agentFee: event.target.value })}
                    />
                    {errors.agentFee !== undefined ? (
                        <div className="invalid-feedback">{errors.agentFee}</div>
                    ) : (
                        <div className="form-hint">За все штуки отметки. Оплату за сам товар указывать не нужно — она считается по цене продажи.</div>
                    )}
                </div>
                <p className="form-hint mb-0">Себестоимость самовыкупа вернётся в отчётах автоматически.</p>
            </form>
        </Modal>
    );
}
