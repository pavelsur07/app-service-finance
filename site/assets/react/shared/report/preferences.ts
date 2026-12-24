export function columnWidth(width: number, viewport: number): number {
    return Math.max(140, Math.min(520, viewport - 160, width));
}

export function readDensity(value: string | null, narrow: boolean): boolean {
    return value === 'compact' || (value !== 'normal' && narrow);
}

export function readBranches(value: string | null, available: readonly string[]): Set<string> {
    try {
        const ids: unknown = JSON.parse(value ?? '[]');
        if (Array.isArray(ids)) {
            const saved = new Set<unknown>(ids);

            return new Set(available.filter(id => saved.has(id)));
        }
    } catch {
        // Старые или повреждённые настройки не мешают открыть отчёт.
    }

    return new Set();
}

export function loadSetting(storage: 'localStorage' | 'sessionStorage', key: string): string | null {
    try {
        return window[storage].getItem(key);
    } catch {
        return null;
    }
}

export function saveSetting(storage: 'localStorage' | 'sessionStorage', key: string, value: string): void {
    try {
        window[storage].setItem(key, value);
    } catch {
        // В приватном режиме настройки остаются в состоянии React.
    }
}

export function scrollStep(viewport: number, firstColumn: number, pinnedTotal: number, starts: readonly number[] = []): number {
    const available = Math.max(1, viewport - firstColumn - pinnedTotal);
    // Переходим к началу последнего видимого столбца. Если он один и шире окна, листаем внутри него.
    let step = available;
    for (const start of starts) {
        if (start > available) break;
        if (start >= 1) step = start;
    }

    return step;
}
