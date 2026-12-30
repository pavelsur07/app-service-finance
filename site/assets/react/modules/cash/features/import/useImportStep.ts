import { useCallback, useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import type { Resource } from '@/react/shared/lib/useResource';
import { importProblem } from './import';
import type { ImportProblem } from './import';

export interface ImportStep<T> {
    resource: Resource<T>;
    /** Файла нет или он не для этого шага: данные показывать нельзя. */
    problem: ImportProblem | null;
    /** Отказ изменяющего запроса: `true` — это про шаг, показан вместо страницы. */
    refuse: (error: unknown) => boolean;
}

/** Данные шага импорта и отказы 409: их показывает `ProblemCard`, а не общая ошибка загрузки. */
export function useImportStep<T>(url: string, uploadHref: string): ImportStep<T> {
    const [problem, setProblem] = useState<ImportProblem | null>(null);
    const refuse = useCallback((error: unknown): boolean => {
        const next = importProblem(error, uploadHref);
        if (next !== null) {
            setProblem(next);
        }

        return next !== null;
    }, [uploadHref]);

    return { resource: useResource<T>(url, refuse), problem, refuse };
}
