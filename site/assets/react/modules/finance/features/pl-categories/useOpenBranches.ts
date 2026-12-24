import { useState } from 'react';

export interface OpenBranches {
    /** null — пользователь ещё ничего не раскрывал. */
    ids: readonly string[] | null;
    set: (ids: readonly string[]) => void;
}

function read(key: string): string[] | null {
    try {
        const value: unknown = JSON.parse(window.localStorage.getItem(key) ?? 'null');

        return Array.isArray(value) ? value.filter((id): id is string => typeof id === 'string') : null;
    } catch {
        return null;
    }
}

/** Раскрытые ветки дерева компании, запоминаются в браузере. */
export function useOpenBranches(companyId: string): OpenBranches {
    const key = `vf.pl-categories.open.${companyId}`;
    const [ids, setIds] = useState<readonly string[] | null>(() => read(key));

    return {
        ids,
        set: (next) => {
            setIds(next);
            try {
                window.localStorage.setItem(key, JSON.stringify(next));
            } catch {
                // Хранилище недоступно (приватный режим): раскрытие живёт до перезагрузки страницы.
            }
        },
    };
}
