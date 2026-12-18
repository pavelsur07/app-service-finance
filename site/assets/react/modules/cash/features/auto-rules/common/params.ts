import { qs } from './routes';

/** Параметры адреса страницы: только непустые, без пробелов по краям. */
export type Params<K extends string> = Partial<Record<K, string>>;

export interface ParamCodec<K extends string> {
    read: (search: string) => Params<K>;
    /** Строка запроса в порядке `keys` — она же уходит в API. */
    toSearch: (params: Params<K>) => string;
}

/** Чтение и запись параметров страницы; создавать на уровне модуля (стабильные функции для useUrlState). */
export function paramCodec<K extends string>(keys: readonly K[]): ParamCodec<K> {
    return {
        read: (search) => {
            const query = new URLSearchParams(search);
            const params: Params<K> = {};
            for (const key of keys) {
                const value = query.get(key)?.trim();
                if (value) {
                    params[key] = value;
                }
            }

            return params;
        },
        toSearch: (params) => qs(Object.fromEntries(keys.map((key) => [key, params[key]]))),
    };
}

/** Новые параметры: пустое значение снимает ключ. */
export function patchParams<K extends string>(params: Params<K>, patch: Params<K>): Params<K> {
    const next: Params<K> = { ...params };
    for (const [key, value] of Object.entries(patch) as [K, string | undefined][]) {
        if (value) {
            next[key] = value;
        } else {
            delete next[key];
        }
    }

    return next;
}

/** Номер страницы из адреса; первая не пишется. */
export function pageOf(value: string | undefined): number {
    const page = Number.parseInt(value ?? '', 10);

    return Number.isFinite(page) && page > 0 ? page : 1;
}

export function pageParam(page: number): string {
    return page > 1 ? String(page) : '';
}
