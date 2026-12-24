import type { components } from '@/api/schema';

export type Category = components['schemas']['CashflowCategoryListItem'];

export interface CashflowCategoriesPageProps {
    companyId: string;
    canWrite: boolean;
    csrfToken: string;
}
