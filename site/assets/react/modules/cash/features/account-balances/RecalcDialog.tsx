import { useId, useState, useRef, useEffect } from 'react';
import { ApiError } from '@/api/client';
import { resolvePeriodDraft } from '@/react/shared/period/periodPresets';
import { Modal } from '@/react/shared/ui/Modal';
import type { Period } from './accountBalances.types';

export interface RecalcDialogProps {
    initial: Period;
    recalculate: (period: Period, signal: AbortSignal) => Promise<void>;
    onDone: () => void;
    onClose: () => void;
}

/** Пересчёт ежедневных остатков всех счетов за выбранные даты. */
export function RecalcDialog({ initial, recalculate, onDone, onClose }: RecalcDialogProps): JSX.Element {
    const [draft, setDraft] = useState(initial);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const id = useId();
    const request = useRef<AbortController | null>(null);
    useEffect(() => () => request.current?.abort(), []);
    const period = resolvePeriodDraft('date', draft.from, draft.to);

    const submit = async (): Promise<void> => {
        if (period === null || busy || request.current) {
            return;
        }
        setBusy(true);
        setError(null);
        try {
            request.current = new AbortController();
            await recalculate(period, request.current.signal);
            onDone();
        } catch (e) {
            request.current = null;
            setError(e instanceof ApiError ? e.message : 'Не удалось пересчитать остатки.');
            setBusy(false);
        }
    };

    return (
        <Modal
            title="Пересчёт остатков"
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>
                        Отмена
                    </button>
                    <button type="submit" form={`${id}-form`} className="btn btn-primary" disabled={busy || period === null}>
                        {busy ? 'Пересчитываем…' : 'Пересчитать'}
                    </button>
                </>
            }
        >
            <form
                id={`${id}-form`}
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    void submit();
                }}
            >
                <p className="text-secondary">
                    Остатки всех счетов компании будут рассчитаны заново по операциям. Сами операции не изменятся.
                </p>
                <div className="row g-3">
                    {(
                        [
                            ['from', 'Дата с'],
                            ['to', 'Дата по'],
                        ] as const
                    ).map(([name, label]) => (
                        <div key={name} className="col-sm-6">
                            <label className="form-label" htmlFor={`${id}-${name}`}>
                                {label}
                            </label>
                            <input
                                type="date"
                                id={`${id}-${name}`}
                                className="form-control"
                                value={draft[name]}
                                disabled={busy}
                                aria-invalid={period === null}
                                aria-describedby={period === null ? `${id}-error` : undefined}
                                onChange={(event) => setDraft({ ...draft, [name]: event.target.value })}
                            />
                        </div>
                    ))}
                </div>
                {period === null && (
                    <div id={`${id}-error`} className="small text-danger mt-2">
                        Проверьте границы периода.
                    </div>
                )}
            </form>
            {error !== null && (
                <div className="alert alert-danger mt-3 mb-0" role="alert">
                    {error}
                </div>
            )}
        </Modal>
    );
}
