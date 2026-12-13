import { describe, it, expect } from 'vitest';
import { groupClients, visibleIds, changes, type Scope } from './model';
describe('Портфель', () => {
    const rows = [
        { id: 'one', name: 'Альфа', client_id: 'A', manageable: true, version: 3, consent_id: 'x' },
        { id: 'two', name: 'Альфа', client_id: 'B' },
    ] as Scope[];
    it('различает клиентов при совпадении названий', () =>
        expect([...groupClients(rows).keys()]).toEqual(['A', 'B']));
    it('убирает закрытые назначения из недавних', () =>
        expect(visibleIds(['gone', 'two', 'one'], [{ ...rows[0], assigned: 'read' }, rows[1]])).toEqual(['one']));
    it('привязывает назначение к версии согласия', () =>
        expect(changes(rows, { one: { employee: 'read' }, two: { employee: 'write' } })).toEqual([
            { scope: 'one', employee: 'employee', permission: 'read', version: 3, consent: 'x' },
        ]));
});
