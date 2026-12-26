import type { components } from '@/api/schema';

export type InvoicePage = components['schemas']['OneCInvoiceListResponse'];
export type InvoiceRow = components['schemas']['OneCInvoiceRowResponse'];
export type InvoiceTotals = InvoicePage['totals'][number];
export type InvoiceCard = components['schemas']['OneCInvoiceCardResponse'];
export type InvoiceStatus = InvoiceRow['status'];
export type StatementPage = components['schemas']['OneCStatementListResponse'];
export type Statement = StatementPage['items'][number];
export type StatementAccount = Statement['accounts'][number];

export interface Period {
    from: string;
    to: string;
}

/** Пропсы острова `onec-documents` из `templates/onec/data.html.twig`. */
export interface DocumentsPageProps {
    connectionId: string;
    connections: { id: string; name: string; disabled: boolean }[];
    /** Готовая подпись «дд.мм.гггг чч:мм» или null — загрузок не было. */
    lastSuccessAt: string | null;
    lastPeriods: { invoices: Period | null; statements: Period | null };
}
