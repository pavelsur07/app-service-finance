/**
 * Закреплённая шапка и нижняя полоса прокрутки широкой таблицы; `destroy` снимает слушатели
 * и убирает копию шапки. `disclose: false` — разметку ячеек не трогать (ею владеет React).
 */
export function stickyTable(card: HTMLElement, options?: { disclose?: boolean }): () => void;
