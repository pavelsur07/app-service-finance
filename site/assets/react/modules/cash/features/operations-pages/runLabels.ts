/** Подписи пересчёта автоправил — прежние тексты страницы. Незнакомый код показывается как есть. */
const REASONS: Readonly<Record<string, string>> = {
    first_assignment: 'Впервые получат статью',
    fill_analytics: 'Получат проект или ЦФО',
    first_counterparty: 'Получат контрагента',
    replace_rule: 'Замена назначения автоправила',
    replace_ai: 'Замена назначения ИИ',
    replace_automatic: 'Замена автоматического назначения с неоднозначным источником',
    protected: 'Текущее назначение защищено',
    conflict: 'Конфликт правил',
    unavailable: 'Недоступная цель',
    other_winner: 'Победило правило вне выбранных',
    SKIPPED_LOCKED_PERIOD: 'Закрытый период',
    SKIPPED_MANUAL_SPLIT: 'Ручная разбивка на несколько статей',
    SKIPPED_DELETED: 'Удалённая операция',
    SKIPPED_TRANSFER_LEG: 'Перевод между счетами',
};
const RESULTS: Readonly<Record<string, string>> = {
    to_apply: 'К применению',
    applied: 'Применено',
    pending: 'В очереди',
    no_change: 'Без изменений',
    stale: 'Изменилось после проверки',
    failed: 'Ошибка обработки',
    missing: 'Операция недоступна',
};
const FIELDS: Readonly<Record<string, string>> = {
    cashflowCategory: 'Статья ДДС',
    counterparty: 'Контрагент',
    projectDirection: 'Проект',
    responsibilityCenterId: 'ЦФО',
};

export const reasonLabel = (code: string): string => REASONS[code] ?? code;
export const resultLabel = (code: string): string => RESULTS[code] ?? code;
export const fieldLabel = (code: string): string => FIELDS[code] ?? code;
export const directionLabel = (direction: 'INFLOW' | 'OUTFLOW'): string => direction === 'INFLOW' ? 'Приток' : 'Отток';
