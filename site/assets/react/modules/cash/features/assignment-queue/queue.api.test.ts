import { afterEach, describe, expect, it, vi } from 'vitest';
import { readQueue } from './queue';
import { assignmentApi, groupRows } from './queue.api';
import type { Plan } from './queue.types';

const reply = (body: unknown): Response => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
const page = (from: number, count: number, total: number): unknown => ({ total, rows: Array.from({ length: count }, (_, i) => ({ id: String(from + i), status: i === 0 && from === 1 ? 'locked' : 'unassigned' })) });

afterEach(() => vi.unstubAllGlobals());

describe('строки группы для выбора', () => {
    it('собирает все страницы и пропускает недоступные', async () => {
        const fetch = vi.fn().mockResolvedValueOnce(reply(page(1, 200, 250))).mockResolvedValueOnce(reply(page(201, 50, 250)));
        vi.stubGlobal('fetch', fetch);
        const rows = await groupRows(readQueue('?importId=i1&page=3'), 'g');
        expect(rows).toHaveLength(249);
        expect(rows[0]?.id).toBe('2');
        expect(fetch.mock.calls.map(([url]) => new URLSearchParams(String(url).split('?')[1]).get('page') ?? '1')).toEqual(['1', '2']);
    });
    it('после отмены следующую страницу не просит', async () => {
        const controller = new AbortController();
        const fetch = vi.fn((_url: string, init?: RequestInit) => {
            controller.abort();

            return init?.signal?.aborted === true ? Promise.reject(new DOMException('Aborted', 'AbortError')) : Promise.resolve(reply(page(1, 200, 400)));
        });
        vi.stubGlobal('fetch', fetch);
        await expect(groupRows(readQueue(''), 'g', controller.signal)).rejects.toThrow();
        expect(fetch).toHaveBeenCalledTimes(1);
    });
});

it('подтверждение отправляет состав плана, ключ и CSRF-токен', async () => {
    const fetch = vi.fn((_url: string, _init?: RequestInit) => Promise.resolve(reply({ id: 'p' })));
    vi.stubGlobal('fetch', fetch);
    await assignmentApi('token').confirm({ id: 'p', items: [{ id: '1' }, { id: '2' }] } as Plan, 'key');
    const [url, init] = fetch.mock.calls[0] ?? [];
    expect(url).toBe('/api/cash/assignment-batches/p/confirm');
    expect(new Headers(init?.headers).get('X-CSRF-Token')).toBe('token');
    expect(JSON.parse(String(init?.body))).toEqual({ key: 'key', ids: ['1', '2'] });
});
