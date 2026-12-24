import { describe, expect, it } from 'vitest';
import { formulaText, totalText, unknownCodesText, usageText } from './labels';
import type { Category } from './plCategories.types';

const item = (over: Partial<Category> = {}): Category => ({
    id: 'a', parentId: null, name: 'a', type: 'LEAF_INPUT', flow: 'EXPENSE', code: null, formula: null, unknownCodes: [], subtracted: false,
    canHaveChildren: true, documentOperations: 0, links: 0, blockedReason: null, exitLinks: [], usedInFormulas: [], ...over,
});

describe('подписи', () => {
    it('использование — только у статей', () => {
        expect(usageText(item({ documentOperations: 312, links: 1 }))).toBe('312 операций, 1 связь');
        expect(usageText(item({ links: 2 }))).toBe('2 связи');
        expect(usageText(item())).toBe('не используется');
        expect(usageText(item({ type: 'SUBTOTAL' }))).toBe('');
    });

    it('итог, формула и неизвестные коды', () => {
        expect(totalText([item(), item(), item(), item(), item({ type: 'KPI' })])).toBe('5 статей · 1 показатель');
        expect(formulaText('A - B * 100')).toBe('= A − B × 100');
        expect(unknownCodesText(['X'])).toBe('неизвестный код X');
        expect(unknownCodesText(['X', 'Y'])).toBe('неизвестные коды X, Y');
    });
});
