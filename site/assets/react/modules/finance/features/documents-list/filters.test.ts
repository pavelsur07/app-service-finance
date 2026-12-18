import { describe, expect, it } from 'vitest';
import { readFilters, toSearch, withFilter, tabHref, chipsFor, EMPTY_CHOICES } from './filters';

describe('URL журнала ОПиУ', () => {
    it('сохраняет фильтры, включая статью с вложенными, нулевую сумму и размер страницы', () => {
        const state = readFilters('?category=cat&includeChildren=1&amountFrom=0&limit=50&page=3&q=АБ&junk=x');
        expect(state).toEqual({ filters: { q: 'АБ', category: 'cat', includeChildren: '1', amountFrom: '0' }, limit: 50, page: 3 });
        expect(readFilters(toSearch(state))).toEqual(state);
    });

    it('сбрасывает страницу при смене фильтра и забывает вложенные при снятии статьи', () => {
        const state = readFilters('?category=cat&includeChildren=1&limit=30&page=2');
        expect(withFilter(state, { category: '' })).toEqual({ filters: {}, page: 1, limit: 30 });
    });

    it('нормализует невалидные номера страниц и лимиты', () => {
        expect(readFilters('?page=-5&limit=1000')).toEqual({ filters: {}, page: 1, limit: 20 });
    });

    it('между активными вкладками переносит фильтры, но не номер страницы', () => {
        const state = readFilters('?direction=income&limit=30&page=2');
        expect(tabHref('index', 'operations', state)).toBe('/documents/operations?direction=income&limit=30');
        expect(tabHref('operations', 'deleted', state)).toBe('/documents/deleted');
        expect(tabHref('deleted', 'index', readFilters('?category=cat'))).toBe('/documents/');
    });

    it('не показывает отсутствующий справочник до ответа API', () => {
        const filters = { projectDirection: 'project', category: 'category' };
        expect(chipsFor(filters, EMPTY_CHOICES).map(chip => chip.label)).toEqual(['Проект: …', 'Статья: …']);
        expect(chipsFor(filters, { ...EMPTY_CHOICES }).map(chip => chip.label)).toEqual(['Проект: не найден', 'Статья: не найдена']);
    });
});
