/** Дата API (Y-m-d) по-русски: 10.11.2026. */
export function day(value: string | null): string {
    const match = value === null ? null : /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);

    return match === null ? (value ?? '—') : `${match[3]}.${match[2]}.${match[1]}`;
}
