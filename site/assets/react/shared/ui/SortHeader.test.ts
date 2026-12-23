import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { SortHeader } from './SortHeader';

const render = (active: boolean, focusable?: boolean): string =>
    renderToStaticMarkup(createElement(SortHeader, { active, dir: 'desc', focusable, onSort: () => undefined, children: 'Выручка' }));

describe('SortHeader', () => {
    it('сортирует кнопкой и сообщает направление', () => {
        expect(render(true)).toMatch(/<th[^>]*aria-sort="descending"[^>]*><button type="button"/);
    });

    it('неактивная колонка без направления', () => {
        expect(render(false)).not.toContain('aria-sort');
    });

    it('копия шапки не добавляет остановку Tab', () => {
        expect(render(true, false)).toContain('tabindex="-1"');
        expect(render(true)).not.toContain('tabindex');
    });
});
