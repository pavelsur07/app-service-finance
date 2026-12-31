import { ApiError } from '@/api/client';
import { errorText } from '@/react/shared/ui/Notice';

export interface FieldFailure<F extends string> {
    /** Сводка над формой; null — всё сказано у полей. */
    message: string | null;
    fields: Partial<Record<F, string>>;
}

/** Отказ сохранения: ошибки известных полей — у полей, остальное — в сводку. */
export function fieldFailure<F extends string>(error: unknown, known: readonly F[], fallback: string): FieldFailure<F> {
    const sent = (error instanceof ApiError ? error.fields : undefined) ?? {};
    const fields: Partial<Record<F, string>> = {};
    const rest: string[] = [];
    Object.entries(sent).forEach(([name, text]) => {
        const field = known.find((item) => item === name);
        if (field === undefined) {
            rest.push(text);
        } else {
            fields[field] = text;
        }
    });

    return { fields, message: rest.length > 0 ? rest.join(' ') : Object.keys(fields).length > 0 ? null : errorText(error, fallback) };
}
