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

/** Документ изменили, провели или закрыли к нему доступ — поможет только его открыть. */
const isRejected = (error: unknown): boolean => error instanceof ApiError && (error.status === 409 || error.status === 403);

export interface DocumentSave {
    saved: SavedState;
    busy: boolean;
    failure: { text: string; conflict: boolean } | null;
    clearFailure: () => void;
    /** null — запрос не удался, причина в `failure`. */
    send: (build: (version: number | null) => SaveRequest) => Promise<SavedDocument | null>;
}

/** Прежний запрос успел провести документ, а форма уже изменена: правки некуда сохранить. */
export class PostedEarlier extends Error {
    constructor() {
        super('Документ уже проведён с прежними данными: ответ на прошлую попытку не дошёл. Последние правки не сохранены.');
    }
}

type Request = (id: string | null, body: SaveRequest) => Promise<SavedDocument>;

/**
 * Отправка с учётом создания, на которое не пришёл ответ (`lost`). Тот же запрос повторяется как был: сервер вернёт
 * прежний результат по ключу. Если форму изменили, прежний запрос повторяется только как черновик — он находит или
 * создаёт документ, но ничего не проводит, а правки ложатся поверх. Повторно провести старые данные нельзя.
 * Вид сохранённого документа не меняется, поэтому с другим видом уходит сразу новый запрос с тем же ключом:
 * если прежний успел выполниться, сервер ответит конфликтом, а форма останется как есть.
 */
export async function sendDocument(saved: Pick<SavedState, 'id' | 'version'>, lost: SaveRequest | null, build: (version: number | null) => SaveRequest, request: Request): Promise<SavedDocument> {
    const body = build(saved.version);
    if (saved.id !== null || lost === null || lost.kind !== body.kind || JSON.stringify(lost) === JSON.stringify(body)) {
        return request(saved.id, body);
    }
    const earlier = await request(null, { ...lost, post: false, confirmZero: false });
    if (earlier.status === 'posted') {
        throw new PostedEarlier();
    }

    return request(earlier.id, build(earlier.version));
}

export function useDocumentSave(initial: SavedState, csrfToken: string): DocumentSave {
    const [saved, setSaved] = useState(initial);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<DocumentSave['failure']>(null);
    const lost = useRef<SaveRequest | null>(null);
    /** На правку сохранённого документа не пришёл ответ: она могла и выполниться. */
    const editLost = useRef(false);

    const request: Request = async (id, body) => {
        try {
            const answer = await saveDocument(id, body, csrfToken);
            // Повтор создания нашёл черновик, который уже правили: правим по первой версии, чтобы сервер ответил конфликтом.
            const result = id === null && answer.status === 'draft' ? { ...answer, version: 1 } : answer;
            lost.current = null;
            editLost.current = false;
            setSaved({ id: result.id, number: result.number, version: result.version });

            return result;
        } catch (error) {
            lost.current = id !== null ? null : isLost(error) ? body : lost.current;
            editLost.current = id !== null && (isLost(error) || (editLost.current && isRejected(error)));
            throw error;
        }
    };
    const send: DocumentSave['send'] = async (build) => {
        setBusy(true);
        setFailure(null);
        try {
            return await sendDocument(saved, lost.current, build, request);
        } catch (error) {
            setFailure(error instanceof PostedEarlier
                ? { text: error.message, conflict: true }
                : {
                    text: errorText(error, 'Нет ответа сервера. Введённое осталось на экране — попробуйте ещё раз.') + (editLost.current && isRejected(error) ? ' Прошлая попытка могла сохраниться — сверьте документ.' : ''),
                    conflict: isRejected(error),
                });

            return null;
        } finally {
            setBusy(false);
        }
    };

    return { saved, busy, failure, clearFailure: () => setFailure(null), send };
}
