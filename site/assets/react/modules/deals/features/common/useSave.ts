import { useEffect, useRef, useState } from 'react';
import { apiFetch, ApiError } from '@/api/client';
import { errorText } from '@/react/shared/ui/Notice';
export type Fields = Record<string, string>;
interface Save<T> {
    busy: boolean;
    redirect: (url: string) => void;
    fields: Fields;
    message: string;
    fail: (fields: Fields, message?: string) => void;
    submit: (url: string, body: unknown, method?: 'POST' | 'PUT') => Promise<T | undefined>;
}
export function useSave<T>(csrfToken: string): Save<T> {
    const [busy, setBusy] = useState(false),
        [fields, setFields] = useState<Fields>({}),
        [message, setMessage] = useState('');
    const [target, redirect] = useState('');
    useEffect(() => {
        if (target) window.location.assign(target);
    }, [target]);
    const pending = useRef<AbortController | null>(null);
    useEffect(() => () => pending.current?.abort(), []);
    const fail = (errors: Fields, text = '') => {
        setFields(errors);
        setMessage(text);
    };
    const submit = async (url: string, body: unknown, method: 'POST' | 'PUT' = 'POST') => {
        if (pending.current) return;
        const request = new AbortController();
        pending.current = request;
        setBusy(true);
        fail({});
        try {
            return await apiFetch<T>(url, { method, body, csrfToken, signal: request.signal });
        } catch (e) {
            if (!request.signal.aborted) fail(e instanceof ApiError ? { ...e.fields } : {}, errorText(e));
        } finally {
            pending.current = null;
            setBusy(false);
        }
    };
    return { busy: busy || Boolean(target), fields, message, fail, submit, redirect };
}
