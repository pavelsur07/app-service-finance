import { FieldError } from '@/react/shared/ui/FieldError';
import { useEffect, useState } from 'react';
import { Modal } from '@/react/shared/ui/Modal';
import { BUDGET_CREATE } from '../../shared/budget-routes';
import type { CreateMethod, NewVersionForm, VersionsPageProps } from '../../shared/budget-page.types';

interface NewVersionDialogProps {
    data: VersionsPageProps;
    initial: NewVersionForm;
    onClose: () => void;
}

export function NewVersionDialog({ data, initial, onClose }: NewVersionDialogProps): JSX.Element {
    const all = [...data.versions, ...data.archived];
    const [name, setName] = useState(initial.name ?? `Вариант ${all.length + 1}`);
    const [method, setMethod] = useState<CreateMethod>(initial.method ?? 'empty');
    const [source, setSource] = useState(initial.copyFrom ?? all[0]?.id ?? '');
    const [nameError, setNameError] = useState(initial.field === 'name' ? (initial.error ?? '') : '');
    const [sourceError, setSourceError] = useState(initial.field === 'copyFrom' ? (initial.error ?? '') : '');
    const [busy, setBusy] = useState(false);
    useEffect(() => {
        const reset = (): void => setBusy(false);
        window.addEventListener('pageshow', reset);
        return () => window.removeEventListener('pageshow', reset);
    }, []);
    const methods: { value: CreateMethod; label: string; reason?: string }[] = [
        { value: 'empty', label: 'Пустой' },
        {
            value: 'copy',
            label: 'Копия варианта',
            reason: all.length === 0 ? `На ${data.year} год копировать нечего` : undefined,
        },
        {
            value: 'fact',
            label: `Из факта ${data.year - 1}`,
            reason: !data.hasLastYearFact ? `Факта ОПиУ за ${data.year - 1} год нет` : undefined,
        },
    ];
    const unavailable = methods.some((item) => item.value === method && item.reason !== undefined);

    return (
        <Modal
            title="Новый вариант бюджета"
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" onClick={onClose} disabled={busy}>
                        Отмена
                    </button>
                    <button type="submit" form="budget-new" className="btn btn-primary" disabled={busy || unavailable}>
                        {busy ? 'Создаю…' : 'Создать'}
                    </button>
                </>
            }
        >
            <form
                id="budget-new"
                method="post"
                action={BUDGET_CREATE}
                noValidate
                aria-busy={busy}
                onSubmit={(event) => {
                    if (
                        busy ||
                        unavailable ||
                        !name.trim() ||
                        (method === 'copy' && !all.some((v) => v.id === source))
                    ) {
                        event.preventDefault();
                        if (!name.trim()) setNameError('Введите название варианта');
                        if (method === 'copy' && !all.some((v) => v.id === source))
                            setSourceError('Выберите вариант-источник');
                        return;
                    }
                    setBusy(true);
                }}
            >
                <input type="hidden" name="_token" value={data.createToken ?? ''} />
                <input type="hidden" name="versionId" value={data.newVersionId} />
                <input type="hidden" name="year" value={data.year} />
                {initial.field === 'form' && (
                    <div className="alert alert-danger" role="alert">
                        {initial.error}
                    </div>
                )}
                <div className="mb-3">
                    <label className="form-label required" htmlFor="budget-new-name">
                        Название
                    </label>
                    <input
                        id="budget-new-name"
                        name="name"
                        className={`form-control${nameError ? ' is-invalid' : ''}`}
                        maxLength={120}
                        required
                        value={name}
                        data-autofocus
                        aria-invalid={Boolean(nameError)}
                        aria-describedby="budget-new-name-error budget-new-name-count"
                        onChange={(event) => {
                            setName(event.target.value);
                            setNameError('');
                        }}
                    />
                    <div className="budget-field-foot">
                        <FieldError id="budget-new-name-error" role="alert">
                            {nameError}
                        </FieldError>
                        <span className="budget-field-foot__count" id="budget-new-name-count">
                            {name.length}/120
                        </span>
                    </div>
                </div>
                <fieldset className="mb-3">
                    <legend className="form-label">Способ</legend>
                    {methods.map((item) => (
                        <label className="form-check" key={item.value}>
                            <input
                                className="form-check-input"
                                type="radio"
                                name="method"
                                value={item.value}
                                checked={method === item.value}
                                disabled={Boolean(item.reason)}
                                onChange={() => setMethod(item.value)}
                            />
                            <span className="form-check-label">
                                {item.label}
                                {item.reason && <span className="text-secondary small"> — {item.reason}</span>}
                            </span>
                        </label>
                    ))}
                </fieldset>
                {method === 'copy' ? (
                    <div>
                        <label className="form-label" htmlFor="budget-new-source">
                            Вариант-источник
                        </label>
                        <select
                            id="budget-new-source"
                            className={`form-select${sourceError ? ' is-invalid' : ''}`}
                            name="copyFrom"
                            value={source}
                            onChange={(event) => {
                                setSource(event.target.value);
                                setSourceError('');
                            }}
                        >
                            {!all.some((v) => v.id === source) && <option value={source}>Выберите вариант</option>}
                            {all.map((v) => (
                                <option key={v.id} value={v.id}>
                                    {v.name} · {v.year} · {v.statusLabel}
                                </option>
                            ))}
                        </select>
                        <div className="form-hint">Год копии берётся из источника — {data.year}.</div>
                        {sourceError && (
                            <FieldError role="alert">
                                {sourceError}
                            </FieldError>
                        )}
                    </div>
                ) : (
                    <div>
                        <span className="form-label">Год</span>
                        <div>
                            {data.year}{' '}
                            <span className="text-secondary small">
                                {method === 'fact'
                                    ? `— план каждого месяца = факт ОПиУ того же месяца ${data.year - 1} года во всех парах «проект × ЦФО»`
                                    : '— год выбран на странице'}
                            </span>
                        </div>
                    </div>
                )}
            </form>
        </Modal>
    );
}
