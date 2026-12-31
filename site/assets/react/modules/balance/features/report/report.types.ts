import type { components } from '@/api/schema';

export type Report = components['schemas']['BalanceReportView'];
export type ReportRow = components['schemas']['BalanceReportRow'];
export type ReportSync = components['schemas']['BalanceReportSync'];

export interface ReportPageProps {
    companyId: string;
}

/** Состояние экрана в адресе. */
export interface ReportUrl {
    /** Пустая строка — сегодня. */
    date: string;
    /** Дата, `none` — без сравнения, пустая строка — по умолчанию (выбирает сервер). */
    compare: string;
    hideZero: boolean;
}
