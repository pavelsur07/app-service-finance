import { describe, expect, it } from 'vitest';
import { isReversible } from './isReversible';

const posted = { status: 'posted', kind: 'operation', reversal: null, fromCash: false, fromAccrual: false };

describe('isReversible', () => {
    it('проведённую операцию можно сторнировать при праве проводить', () => {
        expect(isReversible(posted, true)).toBe(true);
        expect(isReversible(posted, false)).toBe(false);
    });

    it.each([
        ['черновик', { status: 'draft' }],
        ['начальные остатки', { kind: 'opening' }],
        ['уже сторнирован', { reversal: { id: '1', number: '2' } }],
        ['создан операцией ДДС', { fromCash: true }],
        ['создан документом ОПиУ', { fromAccrual: true }],
    ])('нельзя: %s', (_, over) => expect(isReversible({ ...posted, ...over }, true)).toBe(false));
});
