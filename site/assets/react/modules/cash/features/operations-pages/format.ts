import { formatDateRu } from '@/react/shared/period/periodPresets';

/** `2026-12-02T11:30:15+03:00` → `02.12.2026 11:30`: время уже в поясе приложения, без пересчёта браузером. */
export function dateTimeRu(value: string, seconds = false): string {
    return `${formatDateRu(value.slice(0, 10))} ${value.slice(11, seconds ? 19 : 16)}`;
}
