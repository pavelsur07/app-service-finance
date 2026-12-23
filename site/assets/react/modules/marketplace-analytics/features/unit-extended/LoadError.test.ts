import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { LoadError } from './LoadError';
import WidgetsGrid from './widgets/WidgetsGrid';

const noop = (): void => undefined;

describe('LoadError', () => {
    const render = (invalid: boolean): string => renderToStaticMarkup(createElement(LoadError, { text: 'Сбой', invalid, onRetry: noop }));

    it('после сбоя предлагает повтор', () => {
        expect(render(false)).toMatch(/role="alert".*Сбой.*<button[^>]*>Повторить/);
    });

    it('неверные параметры: повтор не поможет — кнопки нет', () => {
        expect(render(true)).toContain('Сбой');
        expect(render(true)).not.toContain('Повторить');
    });
});

describe('WidgetsGrid', () => {
    const render = (isLoading: boolean): string => renderToStaticMarkup(createElement(WidgetsGrid, {
        summary: null, marketplace: 'ozon', isLoading, error: 'Сбой', invalid: false, onRetry: noop, expandedKey: null, expandedGroups: [], onToggle: noop,
    }));

    it('ошибка прежнего отбора не видна, пока грузится новый', () => {
        expect(render(false)).toContain('Сбой');
        expect(render(true)).not.toContain('Сбой');
        expect(render(true)).toContain('Загрузка показателей');
    });
});
