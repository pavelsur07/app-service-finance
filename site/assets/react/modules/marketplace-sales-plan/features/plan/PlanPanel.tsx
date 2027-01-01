import { LoadingState } from '@/react/shared/ui/EmptyState';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { ApiError } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import { errorText } from '@/react/shared/ui/Notice';
import { useDialog } from '@/react/shared/ui/useDialog';
import { count, money, productTitle } from '../../shared/format';
import type { SalesPlanPageProps } from '../../shared/types';
import { BaseMonthPicker } from './BaseMonthPicker';
import type { MonthValues, PlanListing } from './plan.types';
import { PlanDaysTable } from './PlanDaysTable';
import { dayValues, monthValues, saveDaysBody } from './planEdit';
import type { PlanActions } from './usePlan';

export interface PlanPanelProps {
    listingId: string;
    url: string;
    canWrite: boolean;
    channelLabels: SalesPlanPageProps['channelLabels'];
    actions: PlanActions;
    /** Перечитать листинг заново, введённое сбросить. */
    onRefresh: () => void;
    onClose: () => void;
}

/** Боковая панель «листинг × месяц»: месяц целиком и дни; без права записи — те же дни текстом. */
export function PlanPanel({ listingId, url, canWrite, channelLabels, actions, onRefresh, onClose }: PlanPanelProps): JSX.Element {
    const { data, error, notFound, reload } = useResource<PlanListing>(url, ({ code }) => {
        if (code !== 'company_changed') {
            return false;
        }
        window.location.reload();

        return true;
    });
    const [busy, setBusy] = useState(false);
    const close = (): void => {
        if (!busy) {
            onClose();
        }
    };
    const ref = useDialog(close);
    const title = data === null ? 'План товара' : productTitle(data.row);

    return createPortal(
        <>
            {/* Клик мимо не закрывает: в панели — несохранённые дни. */}
            <div className="offcanvas-backdrop fade show" />
            <div className="offcanvas offcanvas-end vf-ops-filters show" tabIndex={-1} role="dialog" aria-modal="true" aria-label={title} ref={ref}>
                <div className="offcanvas-header">
                    <h2 className="offcanvas-title text-truncate" title={title}>{title}</h2>
                    <button type="button" className="btn-close" aria-label="Закрыть" disabled={busy} onClick={close} />
                </div>
                <div className="offcanvas-body">
                    {error !== null && (
                        <div className="alert alert-danger m-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                            <span>{error}</span>
                            {!notFound && <button type="button" className="btn btn-sm" onClick={reload}>Повторить</button>}
                        </div>
                    )}
                    {data === null && error === null && <LoadingState />}
                    {data !== null && (canWrite ? (
                        <PanelForm listingId={listingId} data={data} channelLabels={channelLabels} actions={actions} busy={busy} setBusy={setBusy} onRefresh={onRefresh} onClose={onClose} />
                    ) : (
                        <div className="vf-ops-filters__scroll">
                            <Lead data={data} channelLabels={channelLabels} />
                            <Section label="Месяц целиком">
                                <p className="mb-0">
                                    {count(data.row.plan.qty)} шт · ср. чек, ₽: {money(data.row.plan.average_check, 2)} · себестоимость ед., ₽: {money(data.row.plan.unit_cost, 2)}
                                </p>
                            </Section>
                            <Section label="По дням"><PlanDaysTable days={data.days} /></Section>
                        </div>
                    ))}
                </div>
            </div>
        </>,
        document.body,
    );
}

interface PanelFormProps extends Pick<PlanPanelProps, 'listingId' | 'channelLabels' | 'actions' | 'onRefresh' | 'onClose'> {
    data: PlanListing;
    busy: boolean;
    setBusy: (busy: boolean) => void;
}

/** Enter в любом поле сохраняет дни, а не раскладывает месяц заново. */
function PanelForm({ listingId, data, channelLabels, actions, busy, setBusy, onRefresh, onClose }: PanelFormProps): JSX.Element {
    const was = monthValues(data.row);
    const wasDays = dayValues(data.days);
    const [values, setValues] = useState<MonthValues>(was);
    const [days, setDays] = useState<Readonly<Record<string, string>>>(wasDays);
    const [failure, setFailure] = useState<{ text: string; outdated: boolean } | null>(null);
    // «Назад» во время записи открывает другой листинг: ответ прежней формы не должен закрыть его панель.
    const mounted = useRef(true);
    useEffect(() => {
        mounted.current = true;

        return () => {
            mounted.current = false;
        };
    }, []);
    const [prefilling, setPrefilling] = useState(false);
    const locked = busy || prefilling;
    const set = (patch: Partial<MonthValues>): void => setValues((current) => ({ ...current, ...patch }));
    const run = (request: Promise<void>): void => {
        setBusy(true);
        setFailure(null);
        request.then(
            () => {
                if (mounted.current) {
                    onClose();
                }
            },
            (e: unknown) => {
                setFailure({ text: errorText(e), outdated: e instanceof ApiError && e.code === 'plan_changed' });
                setBusy(false);
            },
        );
    };
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (!locked) {
            run(actions.saveDays(listingId, data.month_label, saveDaysBody(data.month, values, was, days, wasDays)));
        }
    };

    return (
        <form className="d-flex flex-column h-100" onSubmit={submit}>
            <div className="vf-ops-filters__scroll">
                <Lead data={data} channelLabels={channelLabels} />
                {failure !== null && (
                    <div className="alert alert-danger d-flex align-items-center justify-content-between gap-2" role="alert">
                        <span>{failure.text}</span>
                        {/* Сбрасывает введённое, поэтому только когда план изменил кто-то другой. */}
                        {failure.outdated && <button type="button" className="btn btn-sm" disabled={busy} onClick={onRefresh}>Обновить</button>}
                    </div>
                )}
                <Section label="Месяц целиком">
                    <BaseMonthPicker month={data.month} bases={data.bases} disabled={busy} busy={prefilling} setBusy={setPrefilling} load={(base) => actions.baseMonth(listingId, base)} onPrefill={setValues} />
                    <div className="row g-3">
                        <label className="col-4">
                            <span className="form-label">Продажи, шт</span>
                            <input className="form-control vf-num" type="number" min="0" step="1" value={values.qty} onChange={(event) => set({ qty: event.target.value })} />
                        </label>
                        <label className="col-4">
                            <span className="form-label">Ср. чек, ₽</span>
                            <input className="form-control vf-num" inputMode="decimal" value={values.check} onChange={(event) => set({ check: event.target.value })} />
                        </label>
                        <label className="col-4">
                            <span className="form-label">Себест. ед., ₽</span>
                            <input className="form-control vf-num" inputMode="decimal" value={values.cost} onChange={(event) => set({ cost: event.target.value })} />
                        </label>
                    </div>
                    <div className="vf-ops-filters__hint">
                        «Подставить» берёт продажи и чек месяца-основы, ничего не записывая.
                        «Разложить по дням» делит штуки поровну на все дни месяца, 0 — убирает товар из плана месяца; пустая
                        себестоимость при раскладке — цена листинга на 1-е число. Новый чек или себестоимость «Сохранить дни»
                        применит ко всем дням месяца, без них — только к изменённым дням.
                    </div>
                    <div>
                        <button type="button" className="btn" disabled={locked} onClick={() => run(actions.fill([listingId], values))}>Разложить по дням</button>
                    </div>
                </Section>
                <Section label="По дням">
                    <PlanDaysTable days={data.days} values={days} onChange={(date, qty) => setDays((current) => ({ ...current, [date]: qty }))} />
                    <div className="vf-ops-filters__hint">Пусто или 0 — день убрать из плана. Прошлые дни тоже можно править.</div>
                </Section>
            </div>
            <div className="vf-ops-filters__footer">
                <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                <button type="submit" className="btn btn-primary" disabled={locked}>{busy ? 'Записываем…' : 'Сохранить дни'}</button>
            </div>
        </form>
    );
}

function Lead({ data, channelLabels }: { data: PlanListing; channelLabels: SalesPlanPageProps['channelLabels'] }): JSX.Element {
    const { row } = data;

    return (
        <p className="vf-ops-filters__lead">
            <span className="badge bg-secondary-lt">{channelLabels[row.channel] ?? row.channel}</span>
            {' '}SKU {row.sku}{row.name ? ` · ${row.name}` : ''} · {data.month_label}
        </p>
    );
}

function Section({ label, children }: { label: string; children: ReactNode }): JSX.Element {
    return (
        <section className="vf-ops-filters__section" aria-label={label}>
            <div className="vf-ops-label">{label}</div>
            {children}
        </section>
    );
}
