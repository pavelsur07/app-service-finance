import { expect, it } from 'vitest';
import { correctedPage } from './usePageCorrection';

it('возврат на третью страницу не зависит от короткого списка другой вкладки', () => {
    expect(correctedPage(3, null)).toBeNull();
    expect(correctedPage(3, { total: 180, limit: 50 })).toBeNull();
});

it('корректирует только выход за последнюю непустую страницу', () => {
    expect(correctedPage(3, { total: 51, limit: 50 })).toBe(2);
    expect(correctedPage(3, { total: 8, limit: 50, items: [] })).toBe(1);
    expect(correctedPage(3, { total: 8, limit: 50, items: [{}] })).toBeNull();
    expect(correctedPage(3, { total: 0, limit: 50 })).toBeNull();
});
