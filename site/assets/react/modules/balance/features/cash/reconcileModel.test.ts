import { describe, expect, it } from 'vitest';
import type { ReconciledAccount } from './cash.types';
import { splitAccounts, transferBlock } from './reconcileModel';

const row = (name: string, over: Partial<ReconciledAccount> = {}): ReconciledAccount => ({ name, opening: '0', initial: '0', expected: '5', actual: '5', difference: '0', reference: null, opened: null, entry: null, entered: true, ...over });

it('на виду разница, нет связи, другой остаток на начало и не введённый остаток', () => {
    const [bad, good] = splitAccounts({ accounts: [row('ok'), row('diff', { difference: '1' }), row('none', { difference: null }), row('start', { initial: '3' }), row('late', { entered: false })] });
    expect(bad.map(({ name }) => name)).toEqual(['diff', 'none', 'start', 'late']);
    expect(good.map(({ name }) => name)).toEqual(['ok']);
});

describe('передача', () => {
    const ok = { openingOk: true, manual: false };
    it('открыта только тому, кто включил проведение', () => {
        expect(transferBlock(ok, { enabled: true, mine: true })).toBeNull();
        expect(transferBlock(ok, { enabled: false, mine: false })).toContain('включите автопроведение');
        expect(transferBlock(ok, { enabled: true, mine: false })).toContain('другой пользователь');
    });

    it('закрыта при разнице на начало и ручных движениях', () => {
        expect(transferBlock({ ...ok, openingOk: false }, { enabled: true, mine: true })).toContain('на начало');
        expect(transferBlock({ ...ok, manual: true }, { enabled: true, mine: true })).toContain('ручные');
    });
});
