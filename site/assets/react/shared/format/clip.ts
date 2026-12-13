/** Подпись пилюли или чипса фильтра: длиннее 22 знаков — 21 и многоточие. */
export function clip(text: string): string {
    return text.length > 22 ? `${text.slice(0, 21).trim()}…` : text;
}
