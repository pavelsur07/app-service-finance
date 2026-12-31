import { describe, expect, it } from 'vitest';
import { importedText, previewView } from './importPlan';
import type { ImportPlan } from './plCategories.types';

const plan = (over: Partial<ImportPlan> = {}): ImportPlan => ({ created: [], updated: [], unchanged: 0, unresolvedFormulaCodes: [], similar: [], skippedWithSimilar: [], fingerprint: 'f', ...over });
const changed: ImportPlan['updated'] = [{ path: 'Расходы', code: 'EXP', changes: [{ field: 'name', label: 'Название', from: 'а', to: 'б', affectsReport: false }] }];

describe('предпросмотр импорта статей ОПиУ', () => {
    it('по умолчанию только добавление: отличия отдельно от неизменных', () => {
        const view = previewView({ keep: plan({ unchanged: 3 }), update: plan({ updated: changed, unchanged: 2, unresolvedFormulaCodes: ['OLD'] }) });
        expect(view).toMatchObject({ forcedUpdate: false, unchanged: 2, empty: false, updateCodes: ['OLD'] });
        expect(view?.updates).toHaveLength(1);
    });

    it('без режима «только добавить» обновление обязательно', () => {
        expect(previewView({ keep: null, update: plan({ updated: changed, unchanged: 2, unresolvedFormulaCodes: ['OLD'] }) })).toMatchObject({ forcedUpdate: true, unchanged: 2, updateCodes: null });
    });

    it('одинаковые предупреждения не повторяются, шаблон ничего не обновляет', () => {
        const codes = { unresolvedFormulaCodes: ['X'] };
        expect(previewView({ keep: plan(codes), update: plan({ ...codes, updated: changed }) })?.updateCodes).toBeNull();
        expect(previewView({ keep: plan({ unchanged: 5 }), update: null })).toMatchObject({ unchanged: 5, empty: true });
        expect(previewView({ keep: null, update: null })).toBeNull();
    });

    it('итог называет коды, которых нет', () => {
        expect(importedText({ created: 1, updated: 0, unresolvedFormulaCodes: [] })).toBe('Импорт завершён: создано 1, обновлено 0.');
        expect(importedText({ created: 1, updated: 0, unresolvedFormulaCodes: ['A', 'B'] })).toContain('которых в компании нет: A, B.');
    });
});
