import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import type { CounterpartyRow } from './counterparties.types';
import { CounterpartyRowView } from './CounterpartyRowView';
import { ShownNameNote } from './ShownNameNote';

const card: CounterpartyRow = { id: 'id', shownName: 'ООО «Лютик»', name: 'ООО "Лютик"', manualName: false, suggestion: null, inn: null, kpp: null, type: 'LEGAL_ENTITY', archived: false };
const note = (patch: Partial<CounterpartyRow>, canWrite = true): string => renderToStaticMarkup(createElement(ShownNameNote, { card: { ...card, ...patch }, canWrite }));
const row = (patch: Partial<CounterpartyRow>, canWrite = true): string => renderToStaticMarkup(createElement(CounterpartyRowView, {
    item: { ...card, ...patch }, canWrite, busy: false, onApplyName: () => undefined, onResetName: () => undefined, onArchive: () => undefined,
}));

describe('пояснение об отображаемом названии', () => {
    it('без отображаемого названия его нет', () => {
        expect(note({ shownName: card.name })).toBe('');
    });

    it('по правилам — сбросится при переименовании', () => {
        expect(note({})).toMatch(/\(по правилам\).*оно сбросится/);
    });

    it('ручное — даже если совпадает с наименованием', () => {
        const html = note({ shownName: card.name, manualName: true });
        expect(html).toContain('(задано вручную)');
        expect(html).toContain('/counterparties/?q=');
    });

    it('ручное в архиве — сначала вернуть из архива', () => {
        const html = note({ manualName: true, archived: true });
        expect(html).toContain('сначала верните контрагента из архива');
        expect(html).not.toContain('<a ');
    });

    it('без права записи — без советов по изменению', () => {
        expect(note({ manualName: true }, false)).not.toMatch(/Изменение|Вернуть/);
    });
});

describe('строка списка', () => {
    it('исходное показывается, только когда отличается', () => {
        expect(row({ shownName: card.name })).not.toContain('Исходное');
        expect(row({})).toContain('Исходное');
    });

    it('«Вернуть исходное» — только у ручного названия не в архиве', () => {
        expect([row({ manualName: true }), row({}), row({ manualName: true, archived: true })].map((html) => html.includes('Вернуть исходное<'))).toEqual([true, false, false]);
    });

    it('ручное название, равное исходному, можно снять', () => {
        const html = row({ shownName: card.name, manualName: true });
        expect(html).toContain('Вернуть исходное<');
        expect(html).not.toContain('Исходное:');
    });

    it('без права записи нет кнопок изменения', () => {
        const html = row({ manualName: true, suggestion: 'ООО «Другое»' }, false);
        expect(html).toContain('Предложено');
        expect(html).not.toMatch(/Применить|Вернуть исходное/);
    });
});
