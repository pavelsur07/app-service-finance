// Коды из шаблонов ОПиУ. CM4 — операционная прибыль в шаблоне маркетплейса.
const RESULTS = new Set(['GROSS_PROFIT', 'EBITDA', 'CM4', 'NET_PROFIT']);

/** Оформление основных итогов ОПиУ: выделенная строка, чистая прибыль закреплена внизу (`pin`). */
export function resultClass(row: { level: number; code: string | null }, pin = true): string {
    if (row.level !== 1 || row.code === null || !RESULTS.has(row.code)) return '';

    return pin && row.code === 'NET_PROFIT' ? 'fw-bold report-result report-closing' : 'fw-bold report-result';
}
