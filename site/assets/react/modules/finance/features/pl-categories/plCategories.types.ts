import type { components } from '@/api/schema';

export type Category = components['schemas']['PLCategoryListItem'];
export type CategoryList = components['schemas']['PLCategoryList'];
export type MoveDirection = components['schemas']['PLCategoryMoveDirection'];

export interface PlCategoriesPageProps {
    companyId: string;
    canWrite: boolean;
    csrfToken: string;
}

export interface Notice {
    variant: 'success' | 'danger';
    text: string;
}
