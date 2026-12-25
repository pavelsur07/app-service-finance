import { describe, expect, it } from 'vitest';
import { filterQuery, unitExtendedUrl, widgetsUrl } from './unitExtended.api';

const base = { marketplace: 'ozon', periodFrom: '2026-11-01', periodTo: '2026-11-09', tagIds: [], tagsMatchAll: true };

describe('filterQuery', () => {
    it.each([true, false])('единый режим самовыкупов %s для таблицы, виджетов и файла', (selfBuyouts) => {
        const filter = { ...base, selfBuyouts };
        const flag = selfBuyouts ? '1' : '0';
        expect(filterQuery(filter).get('self_buyouts')).toBe(flag);
        expect(unitExtendedUrl(filter, '', false)).toContain(`self_buyouts=${flag}`);
        expect(widgetsUrl(filter)).toContain(`self_buyouts=${flag}`);
    });

    it('период и маркетплейс; без тегов tagsMatch не уходит', () => {
        expect(filterQuery(base).toString()).toBe('periodFrom=2026-11-01&periodTo=2026-11-09&marketplace=ozon');
    });

    it('пустой маркетплейс не отправляется, теги — tags[], «все теги» — tagsMatch=all', () => {
        const query = filterQuery({ ...base, marketplace: '', tagIds: ['a', 'b'] });
        expect(query.has('marketplace')).toBe(false);
        expect(query.getAll('tags[]')).toEqual(['a', 'b']);
        expect(query.get('tagsMatch')).toBe('all');
    });
});

describe('адреса запросов', () => {
    it('таблица: поиск без крайних пробелов и свод по тегам — только когда нужны', () => {
        expect(unitExtendedUrl(base, '  ', false)).toBe('/api/marketplace-analytics/unit-extended?periodFrom=2026-11-01&periodTo=2026-11-09&marketplace=ozon');
        expect(unitExtendedUrl(base, ' SKU 1 ', true)).toBe('/api/marketplace-analytics/unit-extended?periodFrom=2026-11-01&periodTo=2026-11-09&marketplace=ozon&search=SKU+1&withTagSummary=1');
    });

    it('карточки: тот же отбор, что у таблицы', () => {
        expect(widgetsUrl(base)).toBe('/api/marketplace-analytics/unit-extended/widgets?periodFrom=2026-11-01&periodTo=2026-11-09&marketplace=ozon');
    });
});
