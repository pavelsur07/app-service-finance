import { describe, expect, it } from 'vitest';
import type { BudgetVersion } from './budget-page.types';
import { archiveAction, READ_ONLY_HINT, statusAction } from './version-actions';

const draft: BudgetVersion = {
    id: 'draft',
    name: 'План',
    status: 'draft',
    statusLabel: 'Черновик',
    year: 2027,
    copiedFromId: null,
    updatedAt: '',
};

describe('действия с вариантом бюджета', () => {
    it('владелец утверждает и возвращает в черновик, право записи допускает архив и восстановление', () => {
        expect(statusAction(draft, true, true)).toMatchObject({ target: 'approved', reason: null });
        expect(statusAction(draft, true, false).reason).toBe('Утверждает только владелец компании');
        expect(archiveAction(draft, true)).toMatchObject({ target: 'archived', reason: null });
        const approved = { ...draft, status: 'approved' as const };
        expect(statusAction(approved, true, true)).toMatchObject({ target: 'draft', reason: null });
        expect(statusAction(approved, true, false).reason).toBe('Возвращает в черновик только владелец компании');
        expect(statusAction({ ...draft, status: 'archived' }, true, false)).toMatchObject({
            target: 'draft',
            reason: null,
        });
    });
    it('читателю недоступны действия записи', () => {
        for (const status of ['draft', 'approved', 'archived'] as const) {
            expect(statusAction({ ...draft, status }, false, false).reason).toBe(READ_ONLY_HINT);
        }
        expect(archiveAction(draft, false).reason).toBe(READ_ONLY_HINT);
    });
});
