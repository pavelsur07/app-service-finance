import { afterEach, expect, it, vi } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import { mountIsland } from './mountIsland';

const render = vi.hoisted(() => vi.fn());
vi.mock('react-dom/client', () => ({ createRoot: () => ({ render }) }));

afterEach(() => {
    vi.unstubAllGlobals();
    render.mockClear();
});

it('ждёт готовности документа и запускает остров только один раз', () => {
    const dataset = { props: '{"id":7}', page: 'edit' };
    const doc = Object.assign(new EventTarget(), { readyState: 'loading', querySelector: () => ({ dataset }) });
    vi.stubGlobal('document', doc);
    const widget = vi.fn(() => 'Готово');
    mountIsland('example', 'Пример', widget);
    mountIsland('example', 'Пример', widget);
    expect(render).not.toHaveBeenCalled();
    doc.dispatchEvent(new Event('DOMContentLoaded'));
    expect(widget).toHaveBeenCalledWith({ id: 7 }, 'edit');
    expect(render).toHaveBeenCalledTimes(1);
    expect(renderToStaticMarkup(render.mock.calls[0][0])).toBe('Готово');
});

it.each(['{private', 'null'])('повреждённые параметры показывают безопасное сообщение %s', (props) => {
    const dataset = { props };
    vi.stubGlobal('document', { querySelector: () => ({ dataset }) });
    const widget = vi.fn();
    mountIsland('example', 'Пример', widget);
    expect(widget).not.toHaveBeenCalled();
    const html = renderToStaticMarkup(render.mock.calls[0][0]);
    expect(html).toContain('role="alert"');
    expect(html).not.toContain('private');
});

it('оставляет разметку без корня или обязательных параметров страницы', () => {
    const querySelector = vi.fn().mockReturnValueOnce(null).mockReturnValue({ dataset: { props: '{}' } });
    vi.stubGlobal('document', { querySelector });
    mountIsland('example', 'Пример', () => 'Нет');
    mountIsland('example', 'Пример', (_, page) => page ?? null);
    expect(render).not.toHaveBeenCalled();
});
