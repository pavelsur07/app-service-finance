import { cn } from '@/react/shared/lib/cn';
import type { Card, FormOptions } from './document.api';

export interface FieldAttrs {
    id: string;
    'aria-invalid': true | undefined;
    'aria-describedby': string | undefined;
}

export const errorId = (id: string): string => `${id}-error`;

export function fieldAttrs(id: string, error: string | undefined, hint?: string): FieldAttrs {
    const described = [error !== undefined && errorId(id), hint].filter(Boolean).join(' ');

    return { id, 'aria-invalid': error === undefined ? undefined : true, 'aria-describedby': described === '' ? undefined : described };
}

export const inputClass = (error: string | undefined, base = 'form-control'): string => cn(base, error !== undefined && 'is-invalid');

export interface CenterOption {
    id: string;
    label: string;
    archived?: boolean;
}

/** Действующие ЦФО и архивные, которые уже стоят в документе: сервер принимает их только там. */
export function centerOptions(options: FormOptions, card: Card | null, scope: 'header' | 'operation'): CenterOption[] {
    const used = card === null ? [] : [card.responsibilityCenter, ...(scope === 'operation' ? card.operations.map((operation) => operation.responsibilityCenter) : [])];
    const known = new Set(options.responsibilityCenters.map((center) => center.id));
    const archived: CenterOption[] = [];
    for (const center of used) {
        if (center !== null && !known.has(center.id)) {
            known.add(center.id);
            archived.push({ id: center.id, label: center.name, archived: true });
        }
    }

    return [...options.responsibilityCenters, ...archived];
}
