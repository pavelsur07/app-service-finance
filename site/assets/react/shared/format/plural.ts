/** Русское склонение по числу: [1 операция, 2 операции, 5 операций]. */
export function pluralRu(n: number, [one, few, many]: readonly [string, string, string]): string {
    const mod10 = n % 10;
    const mod100 = n % 100;
    if (mod10 === 1 && mod100 !== 11) {
        return one;
    }

    return mod10 >= 2 && mod10 <= 4 && (mod100 < 10 || mod100 >= 20) ? few : many;
}
