import { TYPES } from '@/react/shared/reference-picker/create.api';
export { TYPES };
import type { components } from '@/api/schema';

export type CounterpartyRow = components['schemas']['CounterpartyRow'];
export type CounterpartyList = components['schemas']['CounterpartyList'];
export type NormalizePreview = components['schemas']['CounterpartyNormalizePreview'];
export type CounterpartyRequest = components['schemas']['CounterpartyFormRequest'];

export interface CounterpartiesPageProps {
    /** Только страница правки. */
    id: string | null;
    csrfToken: string;
    canWrite: boolean;
}

export const shortType = (value: string): string => TYPES.find((item) => item.value === value)?.short ?? value;
