import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { LoadError } from './LoadError';

const render = (props: { loading?: boolean; invalid?: boolean } = {}): string =>
    renderToStaticMarkup(createElement(LoadError, { text: 'Сбой', loading: false, invalid: false, onRetry: () => undefined, ...props }));

describe('LoadError', () => {
    it('после сбоя предлагает повтор, во время запроса кнопка неактивна', () => {
        expect(render()).toMatch(/role="alert".*Сбой.*<button[^>]*>Повторить/);
        expect(render()).not.toContain('disabled');
        expect(render({ loading: true })).toMatch(/<button[^>]*disabled=""[^>]*>Повторить/);
    });

    it('неверные параметры: повтор не поможет — кнопки нет', () => {
        expect(render({ invalid: true })).toContain('Сбой');
        expect(render({ invalid: true })).not.toContain('Повторить');
    });
});
