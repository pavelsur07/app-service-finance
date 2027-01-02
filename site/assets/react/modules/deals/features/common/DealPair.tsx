import { useState, type ReactNode } from 'react';
import type { ReferenceItem } from '@/react/shared/reference-picker/model';
import { ReferenceField } from '@/react/shared/reference-picker';
import { changePair, dealChoices, type Pair } from './references';
import type { FinancialCard } from '../deal-card/financial';

interface Props extends Pick<NonNullable<FinancialCard['choices']>, 'projects' | 'pairs'> {
    value: Pair;
    onChange: (pair: Pair) => void;
    prefix?: string;
    errors?: Partial<Record<keyof Pair, ReactNode>>;
    requireProject?: boolean;
}

export function DealPair({ projects, pairs, value, onChange, errors, prefix = '', requireProject }: Props): JSX.Element {
    const [cleared, setCleared] = useState<keyof Pair | null>(null);
    const { projectItems, centers } = dealChoices(projects, pairs, value);
    const field = (key: keyof Pair) => {
        const project = key === 'projectId';
        const title = project ? 'Проект' : 'ЦФО';
        const items: ReferenceItem[] = project ? projectItems : centers;
        const id = value[key];
        const outsidePair = project && value.centerId &&
            !pairs.some(p => p.projectDirectionId === id && p.responsibilityCenterId === value.centerId);
        const unavailable = id && (outsidePair || !items.some(i => i.id === id));
        const original = project
            ? projects.find((p) => p.id === id)?.name
            : pairs.find((p) => p.responsibilityCenterId === id)?.responsibilityCenterName;
        const name = prefix + key;
        return (
            <div className={!requireProject ? 'vf-reference-column' : 'mb-3'}>
                <label className="form-label" htmlFor={name}>
                    {title}
                </label>
                <ReferenceField
                    tree={project}
                    dictionary={project ? 'projects' : 'centers'}
                    items={items}
                    value={id}
                    name={name}
                    buttonProps={{ id: name, 'aria-invalid': Boolean(errors?.[key]) }}
                    placeholder="Не указан"
                    allLabel="Не указан"
                    label={unavailable ? (original ?? title) + ' · вне доступной пары' : undefined}
                    disabled={!project && requireProject && !value.projectId && !id}
                    onChange={(nextId) => {
                        const next = changePair(value, key, nextId, pairs);
                        const other = project ? 'centerId' : 'projectId';
                        setCleared(value[other] && !next[other] ? other : null);
                        onChange(next);
                    }}
                />
                {errors?.[key]}
                {cleared === key && <small role="status">{title} сброшен. Выберите допустимую пару.</small>}
            </div>
        );
    };
    return (
        <>
            {field('projectId')}
            {field('centerId')}
        </>
    );
}
