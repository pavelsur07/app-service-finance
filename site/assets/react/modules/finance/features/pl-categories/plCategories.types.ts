import type { components } from '@/api/schema';

type Schemas = components['schemas'];

export type Category = Schemas['PLCategoryListItem'];
export type CategoryCard = Schemas['PLCategoryCard'];
export type FormOptions = Schemas['PLCategoryFormOptions'];
export type FormRequest = Schemas['PLCategoryFormRequest'];
export type ImportOptions = Schemas['PLCategoryImportOptions'];
export type ImportPlan = Schemas['PLCategoryImportPlan'];
export type ImportPreview = Schemas['PLCategoryImportPreview'];
export type ImportApplyRequest = Schemas['PLCategoryImportApplyRequest'];
export type MarketplacePlan = Schemas['PLMarketplaceExtensionPlan'];
export type TemplateMapping = Schemas['PLTemplateMappingView'];

export interface PlCategoriesPageProps {
    companyId: string;
    canWrite: boolean;
    csrfToken: string;
    /** Правка: id статьи. */
    id: string | null;
    /** Новая статья: родитель из «Добавить вложенную». */
    parent: string;
    /** Импорт: предпросмотр по адресу — `template`, `marketplace`. */
    source: string;
    /** Импорт: предпросмотр из этой компании. */
    sourceCompanyId: string;
}
