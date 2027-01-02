import { ReferenceField } from '@/react/shared/reference-picker';
import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import { formatDecimal } from '@/react/shared/format/amount';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { errorText } from '@/react/shared/ui/Notice';
import { formatAmount } from '../operation/operationForm';
import { capitalize, progressOf, thresholdOf } from './review';
import type { Review } from './review.api';

export interface ReviewBarProps {
    view: Review;
    showAll: boolean;
    canWrite: boolean;
    /** Идёт закрытие или ещё не ушли решения. */
    waiting: boolean;
    hrefFor: (showAll: boolean) => string;
    onMonth: (month: string) => void;
    onShow: (showAll: boolean) => void;
    onThreshold: (threshold: string | null) => Promise<void>;
    onClose: () => void;
}

/** Месяц, порог, режим показа, ход проверки и её закрытие. */
export function ReviewBar({ view, showAll, canWrite, waiting, hrefFor, onMonth, onShow, onThreshold, onClose }: ReviewBarProps): JSX.Element {
    const { decided, total } = progressOf(view);
    const { threshold, source, top_size: topSize } = view.materiality;
    const manual = source === 'manual';

    return (
        <div className="vf-ops-bar vf-review-bar">
            <div className="vf-review-month">
                <ReferenceField
                    items={view.months.map(month => ({ id: month.key, label: capitalize(month.label) }))}
                    buttonProps={{ 'aria-label': 'Месяц проверки' }}
                    placeholder="Месяц проверки" value={view.month} onChange={onMonth}
                />
            </div>
            <span className="vf-review-threshold">
                {'Порог: '}
                {threshold === null
                    ? <strong title="Истории оборота меньше 3 месяцев">{topSize} крупнейших операций</strong>
                    : <><strong title={manual ? 'Задан вручную' : 'Авто: 1% среднего месячного оборота'}>{formatDecimal(threshold, 2)}</strong> {manual ? '(вручную)' : '(авто)'}</>}
            </span>
            {canWrite && (
                <DropdownMenu label="Изменить" ariaLabel="Изменить порог" buttonClassName="btn btn-link vf-review-bar__link" panelClassName="vf-ops-pop vf-ops-pop--sm">
                    {(close) => <ThresholdForm materiality={view.materiality} onSave={(value) => onThreshold(value).then(close)} />}
                </DropdownMenu>
            )}
            {!view.closed && (
                <div className="vf-seg vf-review-show" role="group" aria-label="Какие операции показать">
                    {([[false, 'Нерешённые'], [true, 'Все']] as const).map(([all, label]) => (
                        <a key={label} href={hrefFor(all)} className={all === showAll ? 'active' : undefined} aria-current={all === showAll ? 'true' : undefined} onClick={(e) => { e.preventDefault(); onShow(all); }}>{label}</a>
                    ))}
                </div>
            )}
            <div className="vf-review-bar__end vf-cx-prog" role="status">
                <span>Решено <strong>{decided}</strong> из {total}</span>
                <progress className="w-100" max={total || 1} value={decided} aria-label="Ход проверки" />
            </div>
            {canWrite && !view.closed && decided < total && <span id="review-pending" className="vf-cx-s">Осталось решить {total - decided}</span>}
            {canWrite && !view.closed && (
                <button type="button" className="btn btn-primary btn-sm vf-review-close" disabled={waiting || decided < total} aria-describedby={decided < total ? "review-pending" : undefined} title={decided < total ? 'Закрыть можно, когда решены все операции' : undefined} onClick={onClose}>
                    Закрыть проверку
                </button>
            )}
        </div>
    );
}

function ThresholdForm({ materiality, onSave }: { materiality: Review['materiality']; onSave: (threshold: string | null) => Promise<void> }): JSX.Element {
    const id = useId();
    const [value, setValue] = useState(materiality.source === 'manual' && materiality.threshold !== null ? formatAmount(materiality.threshold) : '');
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        const threshold = thresholdOf(value);
        if (threshold === undefined) {
            setError('Порог — сумма в рублях больше нуля.');

            return;
        }
        setSaving(true);
        onSave(threshold).catch((e: unknown) => {
            setError(errorText(e));
            setSaving(false);
        });
    };

    return (
        <form noValidate onSubmit={submit}>
            <div className="vf-ops-pop__body">
                <label className="form-label" htmlFor={id}>Порог существенности, ₽</label>
                <input
                    id={id}
                    type="text"
                    inputMode="decimal"
                    autoComplete="off"
                    className={`form-control vf-num${error === null ? '' : ' is-invalid'}`}
                    aria-invalid={error === null ? undefined : true}
                    aria-describedby={`${id}-hint`}
                    placeholder={materiality.auto_threshold === null ? 'сумма, ₽' : `авто ${formatDecimal(materiality.auto_threshold, 2)}`}
                    value={value}
                    onChange={(e) => { setValue(e.target.value); setError(null); }}
                />
                <div id={`${id}-hint`} className={error === null ? 'vf-ops-filters__hint' : 'invalid-feedback d-block'} role={error === null ? undefined : 'alert'}>{error ?? 'Пустое поле — считать от оборота.'}</div>
            </div>
            <div className="vf-ops-pop__footer"><button type="submit" className="btn btn-primary btn-sm" disabled={saving}>{saving ? 'Сохраняю…' : 'Сохранить'}</button></div>
        </form>
    );
}
