import { describe, expect, it } from 'vitest';
import type { Category } from './cashflowCategories.types';
import { plText, totalText, usageText } from './labels';

const item = (over: Partial<Category> = {}): Category => ({
    id: 'a', parentId: null, name: 'a', flow: 'both', flowKind: 'OPERATING', code: null, system: false, disabled: false, allowPlDocument: false,
    plCategoryName: null, canHaveChildren: true, canMoveUp: false, canMoveDown: false, transactions: 0, deletedTransactions: 0, links: 0, blockedReason: null, ...over,
});

describe('подписи статей ДДС', () => {
    it('использование: операции и связи', () => {
        expect(usageText(item({ transactions: 312, links: 2 }), false)).toBe('312 операций, 2 связи');
        expect(usageText(item({ links: 1 }), false)).toBe('1 связь');
        expect(usageText(item({ deletedTransactions: 2 }), false)).toBe('2 удалённые операции');
    });

    it('«не используется» — только у обычной статьи без вложенных', () => {
        expect(usageText(item(), false)).toBe('не используется');
        expect(usageText(item(), true)).toBe('');
        expect(usageText(item({ system: true }), false)).toBe('');
        expect(usageText(item({ transactions: 1 }), true)).toBe('1 операция');
    });

    it('статья ОПиУ — только если документ создавать можно', () => {
        expect(plText(item({ allowPlDocument: true, plCategoryName: 'Аренда' }))).toBe('Аренда');
        expect(plText(item({ allowPlDocument: true }))).toBe('статья не выбрана');
        expect(plText(item({ plCategoryName: 'Аренда' }))).toBe('—');
    });

    it('итог называет отключённые, только если они есть', () => {
        expect(totalText([item(), item()])).toBe('2 статьи');
        expect(totalText([item(), item({ disabled: true })])).toBe('2 статьи · 1 отключена');
    });
});
