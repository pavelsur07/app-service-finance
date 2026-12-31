import { useEffect, useState } from 'react';
import { loadSetting, saveSetting } from '@/react/shared/report/preferences';
import type { Notice } from '@/react/shared/ui/Notice';

const KEY = 'vf.next-notice';

const WARNING = '!';

/** Итог для страницы, на которую уходим: замена серверного flash после запроса к API. */
export function leaveNotice(text: string, variant: 'success' | 'warning' = 'success'): void {
    saveSetting('sessionStorage', KEY, (variant === 'warning' ? WARNING : '') + text);
}

/** Итог прошлой страницы вместе с видом плашки — один раз. */
export function useArrivedNotice(): Notice | null {
    const [saved] = useState(() => loadSetting('sessionStorage', KEY));
    useEffect(() => saveSetting('sessionStorage', KEY, ''), []);
    if (saved === null || saved === '') {
        return null;
    }

    return saved.startsWith(WARNING) ? { variant: 'warning', text: saved.slice(WARNING.length) } : { variant: 'success', text: saved };
}

/** Текст итога прошлой страницы — один раз. */
export const useNextNotice = (): string | null => useArrivedNotice()?.text ?? null;
