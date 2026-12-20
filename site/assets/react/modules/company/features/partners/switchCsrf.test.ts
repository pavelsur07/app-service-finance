import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Cabinet } from './model';
import { Portfolio } from './Portfolio';
import { Switcher } from './Switcher';

const token = '<input type="hidden" name="_token" value="switch-token"/>';

describe('Токен переключения компании', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('есть в форме переключателя шапки', () => {
        const html = renderToStaticMarkup(
            createElement(Switcher, {
                own: [{ company: 'one', name: 'Альфа' }],
                member: [],
                clients: [],
                active: 'one',
                action: '/company/active',
                edit: false,
                csrf: 'partner-token',
                switchCsrf: 'switch-token',
            }),
        );
        expect(html).toContain(token);
    });

    it('есть в каждой форме «Мои компании»', () => {
        vi.stubGlobal('location', { search: '?view=own' });
        vi.stubGlobal('localStorage', { getItem: () => null });
        const data = {
            actor: 'user',
            clients: [],
            companies: { one: 'Альфа', two: 'Бета' },
            stats: { clients: 0, companies: 0, expiring: 0, vacant: 0 },
            proposals: [],
            invites: [],
        } as unknown as Cabinet;
        const html = renderToStaticMarkup(
            createElement(Portfolio, { data, run: () => Promise.reject(Error()), switchCsrf: 'switch-token' }),
        );
        expect(html.split('action="/company/active"')).toHaveLength(3);
        expect(html.split(token)).toHaveLength(3);
    });
});
