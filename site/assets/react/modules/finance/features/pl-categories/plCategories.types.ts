import type { components } from '@/api/schema';

export type Category = components['schemas']['PLCategoryListItem'];

export interface PlCategoriesPageProps {
    companyId: string;
    canWrite: boolean;
    csrfToken: string;
}
