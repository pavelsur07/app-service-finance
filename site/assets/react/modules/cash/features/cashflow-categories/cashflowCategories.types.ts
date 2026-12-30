import type { components } from '@/api/schema';

type Schemas = components['schemas'];

export type Category = Schemas['CashflowCategoryListItem'];
export type CategoryCard = Schemas['CashflowCategoryCard'];
export type FormOptions = Schemas['CashflowCategoryFormOptions'];
export type FormRequest = Schemas['CashflowCategoryFormRequest'];
export type ImportPreview = Schemas['CashflowCategoryImportPreview'];
export type GroupChartPlan = Schemas['CashflowGroupChartPlan'];

export interface CashflowCategoriesPageProps {
    companyId: string;
    canWrite: boolean;
    csrfToken: string;
    /** Правка — id статьи. */
    id: string | null;
    /** Новая статья — родитель из «Добавить вложенную». */
    parent: string;
}
