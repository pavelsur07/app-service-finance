import type { components } from '@/api/schema';

export type Tab = 'index' | 'operations' | 'deleted';

export interface DocumentsPageProps {
    tab: Tab;
    canWrite: boolean;
    csrfToken: string;
}

type Schemas = components['schemas'];
export type ForeignAmount = Schemas['DocumentJournalForeign'];
export type OperationRow = Schemas['DocumentJournalOperation'];
export type DocumentRow = Schemas['DocumentJournalRow'];
export type Totals = Schemas['DocumentJournalTotals'];
export type Choice = Schemas['DocumentJournalChoice'];
export type Choices = Schemas['DocumentJournalChoices'];
export type DocumentsPage = Schemas['DocumentJournalPage'];
