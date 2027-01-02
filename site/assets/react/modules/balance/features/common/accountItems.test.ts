import { expect, it } from 'vitest';
import { indexItems, rowsFor } from '@/react/shared/reference-picker/model';
import { accountItems } from './accountItems';

it('сохраняет цепочку по id, занятый и архивный недоступны, длинный остаток справа', () => {
    const accounts = ['a', 'b', 'c'].map((id) => ({
        id,
        name: id,
        code: id,
        article: 'Банк',
        articlePath: [
            { id: 'g', name: 'Деньги / касса' },
            { id: 'h', name: 'Банк' },
        ],
        side: 'asset' as const,
        archived: id === 'c',
        balance: '123456789012345',
    }));
    const data = indexItems(accountItems(accounts, new Set(['b']), { digits: 2, symbol: '₽' }));
    expect(data.all.filter((i) => i.selectable).map((i) => i.id)).toEqual(['a']);
    expect(data.map.get('b')?.disabledReason).toBeTruthy();
    expect(data.map.get('a')?.aside).toContain('₽');
    expect(rowsFor(data, new Set(), 'касса').find((r) => r.item.id === 'a')?.item.path).toBe('Актив › Деньги / касса › Банк');
});
