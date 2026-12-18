import { describe, expect, it } from 'vitest';
import { pageOf, pageParam, patchParams } from '../common/params';
import { appliedChips, listParams } from './filters';

const refs = {
    categories: [{ id: 'c1', name: 'Аренда' }],
    status: [{ value: 'active', label: 'Активные' }, { value: 'disabled', label: 'Отключённые' }, { value: 'all', label: 'Все' }],
    action: [{ value: 'FILL', label: 'Безопасно заполнить пустые поля' }],
    operationType: [{ value: 'OUTFLOW', label: 'Отток' }],
};

describe('listParams', () => {
    it('читает только известные непустые параметры без пробелов', () => {
        expect(listParams.read('?q=%20Яндекс%20&status=all&foo=1&category=&page=2')).toEqual({ q: 'Яндекс', status: 'all', page: '2' });
    });

    it('пишет в постоянном порядке — та же строка уходит в API', () => {
        expect(listParams.toSearch({ to: '2026-12-18', q: 'a b', status: 'disabled' })).toBe('?q=a+b&status=disabled&to=2026-12-18');
        expect(listParams.toSearch({})).toBe('');
    });

    it('«0» не теряется', () => {
        expect(listParams.toSearch(listParams.read('?q=0'))).toBe('?q=0');
    });
});

describe('patchParams', () => {
    it('пустое значение снимает ключ', () => {
        expect(patchParams({ q: 'x', page: '3' }, { q: '', status: 'all', page: '' })).toEqual({ status: 'all' });
    });

    it('страница', () => {
        expect(pageOf('3')).toBe(3);
        expect(pageOf('abc')).toBe(1);
        expect(pageOf(undefined)).toBe(1);
        expect(pageParam(1)).toBe('');
        expect(pageParam(2)).toBe('2');
    });
});

describe('appliedChips', () => {
    it('подписи из справочников и снимаемые ключи', () => {
        expect(appliedChips({ from: '2026-12-01', to: '2026-12-18', status: 'disabled', category: 'c1', includeChildren: '1', action: 'FILL', operationType: 'OUTFLOW', q: 'аренда' }, refs)).toEqual([
            { label: 'Статистика: 01.12.2026 — 18.12.2026', keys: ['from', 'to'] },
            { label: 'Статус: Отключённые', keys: ['status'] },
            { label: 'Статья: Аренда и вложенные', keys: ['category', 'includeChildren'] },
            { label: 'Действие: Безопасно заполнить пустые поля', keys: ['action'] },
            { label: 'Тип операции: Отток', keys: ['operationType'] },
            { label: 'Поиск: «аренда»', keys: ['q'] },
        ]);
    });

    it('неизвестное значение — как есть; без фильтров — пусто', () => {
        expect(appliedChips({ category: 'gone', from: '2026-12-01' }, refs).map((c) => c.label)).toEqual(['Статистика: 01.12.2026 — …', 'Статья: gone']);
        expect(appliedChips({ page: '2' }, refs)).toEqual([]);
    });
});
