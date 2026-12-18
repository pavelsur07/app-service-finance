import { useCallback, useEffect, useRef, useState } from 'react';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { fetchDocuments } from './documents.api';
import { EMPTY_CHOICES, normalizedState, readFilters, toSearch } from './filters';
import type { ListState } from './filters';
import type { Choices, DocumentsPage, Tab } from './documents.types';

interface DocumentList {
    state: ListState;
    navigate: (next: ListState, replace?: boolean) => void;
    hrefFor: (next: ListState) => string;
    data: DocumentsPage | null;
    choices: Choices;
    loading: boolean;
    error: string | null;
    reload: () => void;
    rememberCounterparty: (item: PickerItem) => void;
}

interface ResponseState {
    key: string;
    data: DocumentsPage | null;
    error: string | null;
}

/** URL определяет выборку. Ответ отменённого запроса не может заменить новую страницу. */
export function useDocuments(tab: Tab): DocumentList {
    const { state: requested, navigate: navigateUrl, hrefFor } = useUrlState(readFilters, toSearch);
    const generation = useRef(0);
    const [revision, setRevision] = useState(0);
    // Инвалидируем запрос синхронно: React ещё не успел выполнить cleanup эффекта,
    // когда ответ приходит после смены адреса или повторной загрузки того же адреса.
    const invalidate = useCallback((): void => {
        generation.current += 1;
        setRevision(generation.current);
    }, []);
    const navigate = useCallback((next: ListState, replace?: boolean): void => {
        if (toSearch(next) !== toSearch(readFilters(window.location.search))) invalidate();
        navigateUrl(next, replace);
    }, [invalidate, navigateUrl]);
    useEffect(() => {
        window.addEventListener('popstate', invalidate);

        return () => window.removeEventListener('popstate', invalidate);
    }, [invalidate]);
    const search = toSearch(requested);
    const key = `${tab}:${search}:${revision}`;
    const [response, setResponse] = useState<ResponseState | null>(null);
    const [choices, setChoices] = useState<Choices>(EMPTY_CHOICES);

    useEffect(() => {
        const controller = new AbortController();
        const path = window.location.pathname;
        const isCurrent = (): boolean => !controller.signal.aborted && generation.current === revision
            && path === window.location.pathname && search === toSearch(readFilters(window.location.search));
        if (!isCurrent()) return;

        fetchDocuments(tab, search, controller.signal).then((data) => {
            if (!isCurrent()) return;
            const canonical = normalizedState(data, tab);
            // Сохраняем нормализованный сервером адрес (например, после удаления последней строки).
            const href = `${window.location.pathname}${toSearch(canonical)}`;
            if (toSearch(canonical) !== search) navigate(canonical, true);
            else if (href !== `${window.location.pathname}${window.location.search}`) window.history.replaceState(null, '', href);
            setChoices(data.choices);
            setResponse({ key, data, error: null });
        }, (reason: unknown) => {
            if (!isCurrent()) return;
            setResponse({ key, data: null, error: reason instanceof Error ? reason.message : 'Не удалось загрузить документы' });
        });

        return () => controller.abort();
    }, [key, search, tab, navigate, revision]);

    const data = response?.key === key ? response.data : null;
    const state = data === null ? requested : normalizedState(data, tab);

    const rememberCounterparty = (item: PickerItem): void => setChoices((current) => ({
        ...current,
        counterparties: [{ id: item.id, label: item.label, hint: item.hint ?? null }, ...current.counterparties.filter((choice) => choice.id !== item.id)],
    }));

    return { state, navigate, hrefFor, data, choices, rememberCounterparty, loading: response?.key !== key, error: response?.key === key ? response.error : null, reload: invalidate };
}
