import { describe, expect, it } from 'vitest';
import { auditChanges } from './auditChanges';

const A = '01a2c06f-c76e-7256-ba80-d10a52f6584b';

describe('auditChanges', () => {
    it('простые значения — «было → стало», служебные поля не показываются', () => {
        expect(auditChanges({ description: ['Было', 'Стало'], amount: ['10.00', '12.50'], updatedAt: [{ date: 'x' }, { date: 'y' }] })).toEqual([
            { label: 'Назначение', text: 'Было → Стало' },
            { label: 'Сумма', text: '10.00 → 12.50' },
        ]);
    });

    it('даты Doctrine — по-русски', () => {
        const date = (value: string): object => ({ date: `${value} 00:00:00.000000`, timezone_type: 3, timezone: 'Europe/Moscow' });
        expect(auditChanges({ occurredAt: [date('2026-12-01'), date('2026-12-02')] })).toEqual([{ label: 'Дата операции', text: '01.12.2026 → 02.12.2026' }]);
        expect(auditChanges({ deletedAt: [null, { date: '2026-12-02 11:30:15.000000' }] })).toEqual([{ label: 'Удалена', text: '— → 02.12.2026 11:30' }]);
    });

    it('ссылки без названий — только что произошло', () => {
        expect(auditChanges({ counterparty: [null, {}], cashflowCategory: [{}, null], responsibilityCenterId: [A, A.replace('01a2', '01a3')] })).toEqual([
            { label: 'Контрагент', text: 'задано' },
            { label: 'Статья ДДС', text: 'снято' },
            { label: 'ЦФО', text: 'изменено' },
        ]);
    });

    it('автоправила и ИИ называют источник', () => {
        expect(auditChanges({ mode: 'safe', autoRules: {}, changes: { cashflowCategory: { before: null, after: A } } })).toEqual([
            { label: 'Источник', text: 'автоправило' },
            { label: 'Статья ДДС', text: 'задано' },
        ]);
        expect(auditChanges({ mode: 'ai_auto_apply', aiSuggestion: {}, changes: { cashflowCategory: { before: A, after: A.replace('01a2', '01a3') } } })[0]).toEqual({ label: 'Источник', text: 'ИИ' });
    });

    it('разбивка и сопоставление с планом', () => {
        expect(auditChanges({ splits: [[], [{ amount: '1.00' }]] })).toEqual([{ label: 'Разбивка по статьям', text: 'задано' }]);
        expect(auditChanges({ paymentPlanMatch: { before: null, after: A }, paymentPlanStatus: ['APPROVED', 'PAID'] })).toEqual([
            { label: 'Плановый платёж', text: 'задано' },
            { label: 'Статус планового платежа', text: 'APPROVED → PAID' },
        ]);
    });

    it('незнакомое поле — под своим именем, пустой журнал — пусто', () => {
        expect(auditChanges({ newField: [false, true] })).toEqual([{ label: 'newField', text: 'нет → да' }]);
        expect(auditChanges({ source: 'cli:x' })).toEqual([]);
        expect(auditChanges(null)).toEqual([]);
    });
});
