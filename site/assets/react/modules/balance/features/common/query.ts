/** Строка запроса без пустых значений: `?a=1` или пустая строка. */
export const query = (entries: Readonly<Record<string, string>>): string => {
    const text = new URLSearchParams(Object.entries(entries).filter(([, value]) => value !== '')).toString();

    return text === '' ? '' : `?${text}`;
};
