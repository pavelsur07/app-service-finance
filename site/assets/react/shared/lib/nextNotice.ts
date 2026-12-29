import { useEffect, useState } from 'react';
import { loadSetting, saveSetting } from '@/react/shared/report/preferences';

const KEY = 'vf.next-notice';

/** Сообщение об успехе для страницы, на которую уходим: замена серверного flash после запроса к API. */
export function leaveNotice(text: string): void {
    saveSetting('sessionStorage', KEY, text);
}

/** Сообщение прошлой страницы — один раз. */
export function useNextNotice(): string | null {
    const [text] = useState(() => loadSetting('sessionStorage', KEY));
    useEffect(() => saveSetting('sessionStorage', KEY, ''), []);

    return text === '' ? null : text;
}
