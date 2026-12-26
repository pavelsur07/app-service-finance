import { pluralRu } from '@/react/shared/format/plural';
export function percent(margin: string, amount: string): string {
    return Number(amount) ? Math.round((Number(margin) * 100) / Number(amount)) + '%' : '';
}
export function positions(n: number): string {
    return n + ' ' + pluralRu(n, ['позиция', 'позиции', 'позиций']);
}
