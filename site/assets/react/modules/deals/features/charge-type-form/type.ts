import type { Kind, CostSettings } from '../common/kinds';
const russian = 'абвгдеёжзийклмнопрстуфхцчшщъыьэюя';
const latin = [
    'A',
    'B',
    'V',
    'G',
    'D',
    'E',
    'E',
    'ZH',
    'Z',
    'I',
    'Y',
    'K',
    'L',
    'M',
    'N',
    'O',
    'P',
    'R',
    'S',
    'T',
    'U',
    'F',
    'KH',
    'TS',
    'CH',
    'SH',
    'SHCH',
    '',
    'Y',
    '',
    'E',
    'YU',
    'YA',
];
export function codeFromName(name: string): string {
    return Array.from(name.toLowerCase(), (c) => latin[russian.indexOf(c)] ?? c.toUpperCase())
        .join('')
        .replace(/[^A-Z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 64);
}
export function defaultArticle(kind: Kind, categories: CostSettings['categories']): string {
    if (kind === 'service') return '';
    const codes = kind === 'goods' ? ['COGS_PRODUCT_REV', 'COGS'] : ['COGS_MATERIALS', 'MATERIALS'];
    for (const code of codes) {
        const found = categories.find((c) => c.flow === 'EXPENSE' && c.code?.toUpperCase() === code);
        if (found) return found.id;
    }
    return '';
}
export interface TypeState {
    name: string;
    code: string;
    kind: Kind;
    isActive: boolean;
    expenseCategoryId: string;
}
