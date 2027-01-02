import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';
type CounterpartyRequest = components['schemas']['CounterpartyFormRequest'];
export const LIST_URL = '/api/counterparties';
/** Тип контрагента: подпись в форме и короткая — в списке. */
export const TYPES = [
    { value: 'LEGAL_ENTITY', label: 'Юридическое лицо', short: 'Юр. лицо' },
    { value: 'INDIVIDUAL_ENTREPRENEUR', label: 'Индивидуальный предприниматель', short: 'ИП' },
    { value: 'SELF_EMPLOYED', label: 'Самозанятый', short: 'Самозанятый' },
    { value: 'NATURAL_PERSON', label: 'Физическое лицо', short: 'Физ. лицо' },
] as const;

export function createCounterparty(body: CounterpartyRequest, csrfToken: string, signal?: AbortSignal): Promise<{ id: string }> {
    return apiFetch(LIST_URL, { method: 'POST', body, csrfToken, signal });
}

export function createProject(
    body: components['schemas']['CreateProjectRequest'],
    csrfToken: string,
    signal: AbortSignal,
): Promise<{ id: string; name: string; parentSelectable: boolean | null }> {
    return apiFetch('/api/projects', { method: 'POST', body, csrfToken, signal });
}
