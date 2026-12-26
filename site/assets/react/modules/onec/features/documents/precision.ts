/** Знаков после запятой: 1С передаёт исходную точность, её не округляем; хвостовые нули отбрасываем до `min`. */
export function precision(value: string, min: number): number {
    const fraction = /\.(\d*?)0*$/.exec(value.trim())?.[1] ?? '';

    return Math.max(min, fraction.length);
}
