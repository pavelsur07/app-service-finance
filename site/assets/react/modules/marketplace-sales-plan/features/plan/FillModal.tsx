import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import { count } from '../../shared/format';
import type { MonthValues } from './plan.types';

export interface FillModalProps {
    monthLabel: string;
    /** Отмеченные в таблице. */
    selectedIds: string[];
    /** Листингов под фильтром. */
    total: number;
    /** `null` — все листинги по фильтру. */
    onSave: (listingIds: string[] | null, values: MonthValues) => Promise<void>;
    onClose: () => void;
}

/** «Заполнить месяц»: одинаковый план отмеченным строкам или всем листингам фильтра. */
export function FillModal({ monthLabel, selectedIds, total, onSave, onClose }: FillModalProps): JSX.Element {
    const id = useId();
    // Без отметок выбор «все» — только явный: он перезаписывает план всех листингов.
    const [scope, setScope] = useState<'selected' | 'all' | null>(selectedIds.length > 0 ? 'selected' : null);
    const [values, setValues] = useState<MonthValues>({ qty: '', check: '', cost: '' });
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);
    const set = (patch: Partial<MonthValues>): void => setValues((current) => ({ ...current, ...patch }));
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (scope === null || busy) {
            return;
        }
        setBusy(true);
        setFailure(null);
        onSave(scope === 'all' ? null : selectedIds, values).then(onClose, (e: unknown) => {
            setFailure(errorText(e));
            setBusy(false);
        });
    };

    return (
        <Modal
            title={`Заполнить план на ${monthLabel}`}
            onClose={onClose}
            busy={busy}
            footer={(
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="submit" form={`${id}-form`} className="btn btn-primary" disabled={busy || scope === null}>{busy ? 'Записываем…' : 'Записать план'}</button>
                </>
            )}
        >
            <form id={`${id}-form`} onSubmit={submit}>
                {failure !== null && <div className="alert alert-danger" role="alert"><div>{failure}</div></div>}
                <div className="mb-3" role="radiogroup" aria-label="Каким листингам">
                    <label className="form-check">
                        <input className="form-check-input" type="radio" name={`${id}-scope`} checked={scope === 'selected'} disabled={selectedIds.length === 0} onChange={() => setScope('selected')} />
                        <span className="form-check-label">Отмеченные в таблице листинги: {count(selectedIds.length)}</span>
                    </label>
                    <label className="form-check">
                        <input className="form-check-input" type="radio" name={`${id}-scope`} checked={scope === 'all'} onChange={() => setScope('all')} />
                        <span className="form-check-label">Все листинги по фильтру: {count(total)}</span>
                    </label>
                </div>
                <div className="mb-3">
                    <label className="form-label" htmlFor={`${id}-qty`}>Продажи за месяц, шт на листинг</label>
                    <input className="form-control" id={`${id}-qty`} inputMode="numeric" pattern="[0-9]+" required data-autofocus value={values.qty} onChange={(event) => set({ qty: event.target.value })} />
                    <p className="form-hint">Раскладываются по дням поровну; 0 очищает месяц.</p>
                </div>
                <div className="mb-3">
                    <label className="form-label" htmlFor={`${id}-check`}>Средний чек до СПП, ₽</label>
                    <input className="form-control" id={`${id}-check`} inputMode="decimal" required value={values.check} onChange={(event) => set({ check: event.target.value })} />
                </div>
                <div>
                    <label className="form-label" htmlFor={`${id}-cost`}>Себестоимость единицы, ₽</label>
                    <input className="form-control" id={`${id}-cost`} inputMode="decimal" value={values.cost} onChange={(event) => set({ cost: event.target.value })} />
                    <p className="form-hint mb-0">Пусто — себестоимость листинга на 1-е число месяца.</p>
                </div>
            </form>
        </Modal>
    );
}
