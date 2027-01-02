import { useEffect, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { creationKey } from '../lib/creationKey';
import { searchCounterparties } from '../lib/searchCounterparties';
import type { PickerItem } from '../filters/ListPicker';
import type { ReferenceItem } from './model';
import { ReferencePanel } from './ReferencePanel';
import { createCounterparty, createProject, TYPES } from './create.api';

interface Props {
    project: boolean;
    token: string;
    items: readonly ReferenceItem[];
    back: () => void;
    pick: (item: PickerItem, parentId: string | null, parentSelectable: boolean | null) => void;
}
export function Create({ project, token, items, back, pick }: Props): JSX.Element {
    const [id] = useState(creationKey);
    const [name, setName] = useState('');
    const [inn, setInn] = useState('');
    const [type, setType] = useState('');
    const [parent, setParent] = useState<PickerItem | null>(null);
    const [choosing, choose] = useState(false);
    const [busy, setBusy] = useState(false);
    const [duplicate, setDuplicate] = useState<PickerItem>();
    const [error, setError] = useState('');
    const request = useRef<AbortController>();
    useEffect(() => () => request.current?.abort(), []);
    async function save(): Promise<void> {
        if (busy) return;
        const controller = new AbortController();
        request.current = controller;
        const signal = controller.signal;
        setBusy(true);
        setError('');
        setDuplicate(undefined);
        const parentId = parent?.id ?? null;
        const label = name.trim();
        try {
            let parentSelectable = null;
            if (project) parentSelectable = (await createProject({ id, name: label, parentId }, token, signal)).parentSelectable;
            else {
                const selected = TYPES.find((t) => t.value === type);
                if (!selected) return;
                await createCounterparty(
                    { id, name: label, inn: inn.trim() || null, kpp: null, type: selected.value },
                    token,
                    signal,
                );
            }
            if (!signal.aborted) pick({ id, label }, parentId, parentSelectable);
        } catch (e) {
            if (signal.aborted) return;
            if (!project && e instanceof ApiError && e.fields?.inn && inn.trim()) {
                const matches = await searchCounterparties(inn.trim(), signal).catch(() => []);
                const match = matches.find((i) => i.hint === inn.trim());
                if (match) {
                    setDuplicate(match);
                    return;
                }
            }
            setError(
                e instanceof ApiError
                    ? Object.values(e.fields ?? {}).join(' ') || e.message
                    : 'Не удалось сохранить. Повторите попытку.',
            );
        } finally {
            if (!signal.aborted) setBusy(false);
        }
    }
    if (choosing)
        return (
            <ReferencePanel
                close={() => choose(false)}
                items={items.map((i) => ({ ...i, disabled: false, selectable: true }))}
                tree
                selectedId={parent?.id}
                allLabel="Верхний уровень"
                onSelect={(item) => {
                    setParent(item);
                    choose(false);
                }}
            />
        );
    return (
        <form
            className="p-3 overflow-auto"
            onSubmit={(e) => {
                e.preventDefault();
                e.stopPropagation();
                void save();
            }}
        >
            <fieldset disabled={busy}>
                <label className="form-label">
                    Название
                    <input
                        autoFocus
                        className="form-control"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        required
                        maxLength={255}
                    />
                </label>
                {project ? (
                    <button className="btn" type="button" onClick={() => choose(true)}>
                        Входит в · {parent?.label ?? 'Верхний уровень'}
                    </button>
                ) : (
                    <>
                        <label className="form-label">
                            Тип
                            <select className="form-select" required value={type} onChange={(e) => setType(e.target.value)}>
                                <option value="">Выберите тип</option>
                                {TYPES.map((t) => (
                                    <option key={t.value} value={t.value}>
                                        {t.label}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="form-label">
                            ИНН
                            <input
                                className="form-control"
                                value={inn}
                                onChange={(e) => {
                                    setInn(e.target.value);
                                    setDuplicate(undefined);
                                }}
                            />
                        </label>
                    </>
                )}
                {duplicate && (
                    <div>
                        {duplicate.label}{' '}
                        <button type="button" className="btn" onClick={() => pick(duplicate, null, null)}>
                            Выбрать
                        </button>
                    </div>
                )}
                {error && (
                    <div role="alert" className="text-danger">
                        {error}
                    </div>
                )}
                <div className="btn-list mt-2">
                    <button type="button" className="btn" onClick={back}>
                        Назад
                    </button>
                    <button type="submit" className="btn btn-primary" disabled={!name.trim()}>
                        Сохранить
                    </button>
                </div>
            </fieldset>
        </form>
    );
}
