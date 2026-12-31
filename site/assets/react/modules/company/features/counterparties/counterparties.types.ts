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

/** Тип контрагента: подпись в форме и короткая — в списке. */
export const TYPES = [
    { value: 'LEGAL_ENTITY', label: 'Юридическое лицо', short: 'Юр. лицо' },
    { value: 'INDIVIDUAL_ENTREPRENEUR', label: 'Индивидуальный предприниматель', short: 'ИП' },
    { value: 'SELF_EMPLOYED', label: 'Самозанятый', short: 'Самозанятый' },
    { value: 'NATURAL_PERSON', label: 'Физическое лицо', short: 'Физ. лицо' },
] as const;

export const shortType = (value: string): string => TYPES.find((item) => item.value === value)?.short ?? value;
