import type { Operation } from './payroll.types';

function cents(value: string): bigint {
    const [whole, fraction = ''] = value.split('.');
    return BigInt(whole || '0') * 100n + BigInt(fraction.padEnd(2, '0'));
}

export function add(a: string, b: string): string {
    const sum = cents(a) + cents(b);
    return String(sum / 100n) + '.' + String(sum % 100n).padStart(2, '0');
}

export function byProject(operations: Operation[]): Record<string, {fixed: string; bonus: string}> {
    const result: Record<string, {fixed: string; bonus: string}> = {};
    for (const {project, kind, amount} of operations) {
        const row = result[project] ??= {fixed: '0', bonus: '0'};
        row[kind] = add(row[kind], amount);
    }
    return result;
}
