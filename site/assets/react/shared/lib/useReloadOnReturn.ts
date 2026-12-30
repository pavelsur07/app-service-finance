import { useEffect } from 'react';

/** «Назад» после сохранения: браузер мог вернуть замершую страницу с прежними данными и ключом — читаем её заново. */
export function useReloadOnReturn(saving: boolean): void {
    useEffect(() => {
        const comeBack = (event: PageTransitionEvent): void => {
            if (event.persisted && saving) {
                window.location.reload();
            }
        };
        window.addEventListener('pageshow', comeBack);

        return () => window.removeEventListener('pageshow', comeBack);
    }, [saving]);
}
