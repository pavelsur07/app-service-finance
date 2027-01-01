import { useEffect, useRef, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';

interface Save<T> {
    busy:boolean;
    error:string;
    save:(url:string,body:object,done:(result:T)=>void)=>Promise<void>;
}

export function useBalanceSave<T = unknown>(csrfToken:string):Save<T> {
    const [busy,setBusy] = useState(false);
    const [error,setError] = useState('');
    const current = useRef<AbortController|null>(null);
    useEffect(()=>()=>current.current?.abort(),[]);
    async function save(url:string,body:object,done:(result:T)=>void):Promise<void> {
        if (current.current) return;
        const controller = new AbortController();
        current.current = controller;
        setBusy(true);
        setError('');
        try {
            const result = await apiFetch<T>(url,{method:'POST',csrfToken,body,signal:controller.signal});
            if (!controller.signal.aborted) done(result);
        } catch (e) {
            if (!controller.signal.aborted) setError(e instanceof ApiError ? Object.values(e.fields ?? {}).join(' ') || e.message : 'Не удалось сохранить. Повторите попытку.');
        } finally {
            current.current = null;
            if (!controller.signal.aborted) setBusy(false);
        }
    }
    return {busy,error,save};
}
