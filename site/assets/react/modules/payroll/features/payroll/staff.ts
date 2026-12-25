import type { Employee } from './payroll.types';

type Person = Pick<Employee, 'name' | 'position' | 'archived'>;
export type Status = '' | 'active' | 'archived';

export function readStatus(search: string): Status {
    const status = new URLSearchParams(search).get('status');
    return status === 'active' || status === 'archived' ? status : '';
}

function normalize(value: string): string {
    return value.trim().toLowerCase().replace(/ё/g, 'е');
}

export function filterStaff<T extends Person>(people: T[], query: string, status: Status): T[] {
    const term = normalize(query);
    return people.filter(person =>
        (!status || person.archived === (status === 'archived')) &&
        normalize(person.name + ' ' + person.position).includes(term)
    );
}
