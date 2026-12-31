import { useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { errorText } from '@/react/shared/ui/Notice';
import { saveDocument } from './document.api';
import type { SavedDocument, SaveRequest } from './document.types';

export interface SavedState {
    /** null — документ ещё не создан. */
    id: string | null;
    number: string;
    version: number | null;
}

/** Ответ не дошёл: сервер мог и выполнить запрос. */
const isLost = (error: unknown): boolean => !(error instanceof ApiError) || error.status === 0 || error.status >= 500;

export interface DocumentSave {
    saved: SavedState;
    busy: boolean;
    failure: { text: string; conflict: boolean } | null;
    clearFailure: () => void;
    /** null — запрос не удался, причина в `failure`. */
    send: (build: (version: number | null) => SaveRequest) => Promise<SavedDocument | null>;
}

/**
 * Сохранение с повтором. Запрос без ответа сначала повторяется как был: сервер вернёт прежний результат
 * по ключу, и правки, внесённые после обрыва, лягут поверх него, а не во второй документ.
 */
export function useDocumentSave(initial: SavedState, csrfToken: string): DocumentSave {
    const [saved, setSaved] = useState(initial);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<DocumentSave['failure']>(null);
    const lost = useRef<{ id: string | null; body: SaveRequest } | null>(null);

    const request = async (id: string | null, body: SaveRequest): Promise<SavedDocument> => {
        try {
            const result = await saveDocument(id, body, csrfToken);
            lost.current = null;
            setSaved({ id: result.id, number: result.number, version: result.version });

            return result;
        } catch (error) {
            // Правка черновика без проведения не повторяется: её повтор — конфликт версий.
            lost.current = isLost(error) && (id === null || body.post) ? { id, body } : null;
            throw error;
        }
    };
    const send: DocumentSave['send'] = async (build) => {
        setBusy(true);
        setFailure(null);
        try {
            const body = build(saved.version);
            const previous = lost.current;
            if (previous === null || JSON.stringify(previous.body) === JSON.stringify(body)) {
                return await request(saved.id, body);
            }
            const earlier = await request(previous.id, previous.body);

            return earlier.status === 'posted' ? earlier : await request(earlier.id, build(earlier.version));
        } catch (error) {
            setFailure({ text: errorText(error, 'Нет ответа сервера. Введённое осталось на экране — попробуйте ещё раз.'), conflict: error instanceof ApiError && error.status === 409 });

            return null;
        } finally {
            setBusy(false);
        }
    };

    return { saved, busy, failure, clearFailure: () => setFailure(null), send };
}
