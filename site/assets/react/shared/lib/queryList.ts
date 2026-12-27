/** `name[]=`, `name[0]=` (ссылки Twig) и скаляр `name=` (старые ссылки) — список без пустых и повторов. */
export function queryList(params: URLSearchParams, name: string): string[] {
    const key = new RegExp(`^${name}(\\[\\d*\\])?$`);
    const values: string[] = [];
    params.forEach((value, param) => {
        if (key.test(param) && value !== '' && !values.includes(value)) {
            values.push(value);
        }
    });

    return values;
}
