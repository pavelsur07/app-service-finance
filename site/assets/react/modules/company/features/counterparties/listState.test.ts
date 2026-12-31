import { describe, expect, it } from 'vitest';
import { chipsFor, EMPTY, isNarrowed, readState, toSearch, withFilter } from './listState';

describe('адрес списка контрагентов', () => {
    it.each(['', '?q=%D0%B0+%D0%B1&type=NATURAL_PERSON&show_archived=1&limit=20&page=3'])('читается и собирается обратно: «%s»', (search) => {
        expect(toSearch(readState(search))).toBe(search);
    });

    it.each(['?page=0', '?page=abc', '?page=-1', '?page=1e3', '?limit=0', '?limit=201', '?type=OTHER', '?show_archived=0', '?q=++'])('неверное значение заменяется обычным: %s', (search) => {
        expect(readState(search)).toEqual(EMPTY);
    });

    it('новый отбор возвращает на первую страницу и сохраняет размер', () => {
        expect(withFilter({ ...EMPTY, page: 4, limit: 20 }, { q: 'а' })).toEqual({ ...EMPTY, q: 'а', limit: 20 });
    });

    it('чипы снимают каждый свой фильтр', () => {
        const state = { ...EMPTY, q: 'а', type: 'LEGAL_ENTITY', archived: true, page: 2 };
        expect(chipsFor(state).map((chip) => [chip.label, toSearch(chip.without)])).toEqual([
            ['Поиск: «а»', '?type=LEGAL_ENTITY&show_archived=1'],
            ['Тип: Юр. лицо', '?q=%D0%B0&show_archived=1'],
            ['С архивом', '?q=%D0%B0&type=LEGAL_ENTITY'],
        ]);
    });

    it('архив список не сужает', () => {
        expect([isNarrowed({ ...EMPTY, archived: true }), isNarrowed({ ...EMPTY, q: 'а' }), isNarrowed({ ...EMPTY, type: 'LEGAL_ENTITY' })]).toEqual([false, true, true]);
    });
});
