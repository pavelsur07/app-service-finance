import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import type { BudgetGridRow } from './budget-grid.types';
import { BudgetRulePanel } from './BudgetRulePanel';

const row: BudgetGridRow = {
    id: 'a', code: null, name: 'Продажи', level: 1, type: 'LEAF_INPUT', flow: 'income', format: 'MONEY', editable: false,
    values: { '2026-01': '100.00' }, total: '100.00', comments: {}, rule: { percent: '10.00', baseCategoryId: 'b', baseName: 'Услуги' },
};
const render = (outdated: boolean): string => renderToStaticMarkup(createElement(BudgetRulePanel, {
    rulesUrl: '/r', rulesDeleteUrl: '/rd', csrfToken: 't', pair: { projectDirectionId: 'p', responsibilityCenterId: 'c' }, rows: [row],
    busy: false, outdated, onChanged: () => undefined, write: (request) => request(), onClose: () => undefined,
}));

describe('BudgetRulePanel', () => {
    it('пока сетка не обновлена, «изменить» не подставляет прежний процент', () => {
        expect(render(true)).toMatch(/<button[^>]*disabled=""[^>]*>изменить/);
        expect(render(false)).not.toMatch(/<button[^>]*disabled=""[^>]*>изменить/);
    });
});
