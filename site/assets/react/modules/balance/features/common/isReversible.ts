export interface Reversible {
    status: string;
    kind: string;
    reversal: unknown;
    fromCash: boolean;
    fromAccrual: boolean;
}

/** Можно ли оформить сторно: проведён, не начальные остатки, ещё не сторнирован и не создан операцией ДДС или документом ОПиУ. */
export const isReversible = (document: Reversible, canPost: boolean): boolean =>
    canPost && document.status === 'posted' && document.kind !== 'opening' && document.reversal === null && !document.fromCash && !document.fromAccrual;
