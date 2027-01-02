import { it, expect } from 'vitest';
import { centerOptions } from './fields';
import type { Card, FormOptions } from './document.api';

it('сохраняет архивный центр для подписи без повторного назначения', () => {
    const options = { responsibilityCenters: [] } as unknown as FormOptions;
    const card = { responsibilityCenter: { id: 'old', name: 'Центр' }, operations: [] } as unknown as Card;
    expect(centerOptions(options, card, 'header')).toEqual([{ id: 'old', label: 'Центр', archived: true }]);
});
