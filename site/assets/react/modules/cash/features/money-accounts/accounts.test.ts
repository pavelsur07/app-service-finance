import { it, expect } from 'vitest';
import { payload, errors, read, serialize, details } from './accounts';
const draft = {
    type: 'bank',
    name: 'Банк',
    currency: 'RUB',
    opening_balance: '1 234,50',
    opening_balance_date: '2027-01-02',
    is_default: false,
    minimum_safe_balance: '',
    account_number: '123',
    location: 'Офис',
    bic: '123 456 789',
};
it('проверяет только изменённый номер', () => {
    expect(errors(draft, null)).toHaveProperty('account_number');
    expect(errors(draft, draft)).toEqual({});
    expect(payload(draft)).toMatchObject({ opening_balance: '1234.50', bic: '123456789' });
    expect(payload(draft)).not.toHaveProperty('location');
    expect(payload({ ...draft, type: 'cash' })).not.toHaveProperty('bic');
    expect(details('ewallet', false)).toEqual(['provider', 'wallet_id']);
});
it('сохраняет вкладку, поиск, размер и страницу', () => {
    const state = read('?q=Банк&tab=closed&page=2&limit=2');
    expect(read(serialize(state))).toEqual(state);
    expect(state.page).toBe(2);
});
