import { expect, it } from 'vitest';
import { codeFromName, defaultArticle } from './type';
it('транслитерирует название в пределах длины кода', () => {
    expect(codeFromName(' Сборка мебели № 1 ')).toBe('SBORKA_MEBELI_1');
    expect(codeFromName('Щётки и крепёж')).toBe('SHCHETKI_I_KREPEZH');
    expect(codeFromName('ю'.repeat(100))).toHaveLength(64);
});
it('выбирает доступные статьи расходов только по коду', () => {
    const categories = [
        { id: 'a', code: 'COGS_PRODUCT_REV', name: 'Себестоимость', flow: 'EXPENSE' },
        { id: 'b', code: 'COGS_MATERIALS', name: 'Материалы', flow: 'EXPENSE' },
    ];
    expect(defaultArticle('goods', categories)).toBe('a');
    expect(defaultArticle('material', categories)).toBe('b');
    expect(defaultArticle('service', categories)).toBe('');
    expect(defaultArticle('goods', [])).toBe('');
    expect(defaultArticle('goods', [{ ...categories[0], flow: 'INCOME' }])).toBe('');
});
