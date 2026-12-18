import type { components } from '@/api/schema';

export type PlReport = components['schemas']['PlReportResponse'];
export type PlReportFilters = PlReport['filters'];
export type PlReportRow = PlReport['rows'][number];
export type PlReportColumn = PlReport['columns'][number];

export interface NamedRef {
    id: string;
    name: string;
}

export interface PeriodPreset {
    label: string;
    from: string;
    to: string;
}

/** Пропсы острова `pl-report` из `templates/finance/report/preview.html.twig`. */
export interface PlReportPageProps {
    /** Компания, для которой открыта страница: уходит в запросы к API. */
    companyId: string;
    /** Адрес страницы, разобранный сервером: панель видна до ответа API. */
    filters: PlReportFilters;
    projects: NamedRef[];
    centers: NamedRef[];
    /** Даты считает сервер. */
    presets: PeriodPreset[];
    taxProfile: {
        /** null — режим не выбран. */
        label: string | null;
        editUrl: string | null;
    };
    /** `journal` — «Документы ОПиУ → Операции»: туда ведёт сумма ячейки. */
    routes: { api: string; xlsx: string; json: string; journal: string };
}
