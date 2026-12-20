import { beforeEach, describe, expect, it, vi } from 'vitest';
import { bindPageToCompany } from './page_company.js';

const company = '0190f2a4-0000-7000-8000-000000000001';

function openPage(pageCompany: string | undefined = company) {
    const listeners: ((event: unknown) => void)[] = [];
    const send = vi.fn((_input: unknown, _init?: RequestInit) => Promise.resolve(new Response()));
    const page = {
        location: new URL('https://app.example.test/finance/'),
        document: {
            querySelector: () => (pageCompany ? { dataset: { pageCompany } } : null),
            addEventListener: (_type: string, listener: (event: unknown) => void) => listeners.push(listener),
        },
        fetch: send as (input: unknown, init?: RequestInit) => Promise<Response>,
    };
    bindPageToCompany(page);
    const submit = (attributes: Record<string, string>) => {
        const formData = new FormData();
        const target = { getAttribute: (name: string) => attributes[name] ?? null };
        listeners.forEach((listener) => listener({ target, formData }));
        return formData.get('_page_company');
    };
    const header = () => new Headers(send.mock.lastCall?.[1]?.headers).get('X-Page-Company');
    return { page, send, submit, header };
}

describe('Компания страницы', () => {
    let opened: ReturnType<typeof openPage>;
    beforeEach(() => {
        opened = openPage();
    });

    it('добавляется к POST-форме сайта', () => {
        expect(opened.submit({ method: 'post' })).toBe(company);
        expect(opened.submit({ method: 'POST', action: '/counterparties/new' })).toBe(company);
    });

    it('не добавляется к GET-форме и к форме чужого сайта', () => {
        expect(opened.submit({})).toBeNull();
        expect(opened.submit({ method: 'get' })).toBeNull();
        expect(opened.submit({ method: 'post', action: 'https://pay.example.org/' })).toBeNull();
    });

    it('уходит заголовком изменяющего fetch вместе с заголовками вызова', async () => {
        await opened.page.fetch('/api/cash/rules', { method: 'post', headers: { 'X-CSRF-Token': 'token' }, body: '{}' });
        expect(opened.header()).toBe(company);
        const init = opened.send.mock.lastCall?.[1];
        expect(new Headers(init?.headers).get('X-CSRF-Token')).toBe('token');
        expect(init?.body).toBe('{}');
    });

    it('уходит и с объектом Request (openapi-fetch)', async () => {
        const request = new Request('https://app.example.test/api/x', { method: 'DELETE', headers: { 'X-CSRF-Token': 'token' } });
        await opened.page.fetch(request);
        expect(opened.header()).toBe(company);
        expect(new Headers(opened.send.mock.lastCall?.[1]?.headers).get('X-CSRF-Token')).toBe('token');
    });

    it('не уходит с чтением и на чужой адрес', async () => {
        await opened.page.fetch('/api/products');
        expect(opened.header()).toBeNull();
        await opened.page.fetch('https://api.example.org/x', { method: 'POST' });
        expect(opened.header()).toBeNull();
    });

    it('поясняет отказ сервера один раз и отдаёт ответ вызвавшему', async () => {
        const element = () => ({ dataset: {}, setAttribute: vi.fn(), addEventListener: vi.fn(), append: vi.fn(), textContent: '' });
        const shown: unknown[] = [];
        const document = Object.assign(opened.page.document, {
            createElement: vi.fn(element),
            body: { append: (box: unknown) => shown.push(box) },
        });
        document.querySelector = () => (shown.length ? { dataset: { pageCompany: '' } } : null);
        const reject = (code: string) => {
            const body = { error: { code, message: 'Страница открыта для другой компании.' } };
            opened.send.mockResolvedValueOnce(Response.json(body, { status: 409 }));
            return opened.page.fetch('/api/x', { method: 'POST' });
        };

        await reject('version_conflict');
        expect(shown).toHaveLength(0);
        const response = await reject('company_changed');
        await reject('company_changed');
        expect(shown).toHaveLength(1);
        expect(document.createElement.mock.results[2].value.textContent).toBe('Страница открыта для другой компании.');
        expect((await response.json()).error.code).toBe('company_changed');
    });

    it('без компании страница ничего не меняет', () => {
        const empty = openPage('');
        expect(empty.page.fetch).toBe(empty.send);
        expect(empty.submit({ method: 'post' })).toBeNull();
    });
});
