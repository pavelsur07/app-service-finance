import { describe, expect, it } from 'vitest';
import { restoreSelection } from './runSelection';

const filter = { from: '2026-12-01', to: '2026-12-29', mode: 'safe' as const, accounts: ['a1', 'a2'], rules: ['r1'] };
const options = (...ids: string[]) => ids.map((id) => ({ id, name: id }));

describe('restoreSelection', () => {
    it('доступная выборка — без изменений', () => {
        expect(restoreSelection(filter, options('a1', 'a2', 'a3'), options('r1'))).toEqual({ filter, lost: [], widened: [] });
        expect(restoreSelection({ ...filter, accounts: [], rules: [] }, [], [])).toEqual({ filter: { ...filter, accounts: [], rules: [] }, lost: [], widened: [] });
    });

    it('часть недоступна — остаток сохраняется', () => {
        expect(restoreSelection(filter, options('a2'), options('r1'))).toEqual({ filter: { ...filter, accounts: ['a2'] }, lost: ['счета — 1'], widened: [] });
    });

    it('недоступно всё выбранное — выборка расширилась бы до «все»', () => {
        expect(restoreSelection(filter, options('a1', 'a2'), options('r9'))).toEqual({ filter: { ...filter, rules: [] }, lost: ['правила — 1'], widened: ['rules'] });
    });
});
