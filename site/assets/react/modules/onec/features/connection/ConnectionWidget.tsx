import { useEffect, useMemo, useRef, useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { cardUrl, connectionApi } from './connection.api';
import type { ConnectionCard, ConnectionPageProps, IssuedToken, Pending } from './connection.types';
import { ConnectionView } from './ConnectionView';
import { linkNotice } from './format';

/** Остров «Подключение 1С»: карточка из `/api/onec/connections/{id}`, после каждого действия перечитывается. */
export function ConnectionWidget({ connectionId, name, canWrite, csrfToken }: ConnectionPageProps): JSX.Element {
    const card = useResource<ConnectionCard>(cardUrl(connectionId));
    const { data, loading, reload } = card;
    const api = useMemo(() => connectionApi(connectionId, csrfToken), [connectionId, csrfToken]);
    const rootRef = useRef<HTMLDivElement>(null);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [dialog, setDialog] = useState<'reissue' | 'disable' | null>(null);
    // Токен живёт только на экране: второй раз сервер его не отдаст.
    const [token, setToken] = useState<IssuedToken | null>(null);
    const [pending, setPending] = useState<Pending | null>(null);
    // Сохранённое значение уже в новой карточке.
    useEffect(() => setPending(null), [data]);

    const showTop = (): void => rootRef.current?.scrollIntoView({ block: 'start' });
    const save = (change: Pending, request: Promise<void>, done: string): void => {
        setPending(change);
        setNotice(null);
        request.then(
            () => {
                setNotice({ variant: 'success', text: done });
                reload();
            },
            (e: unknown) => {
                setPending(null);
                setNotice({ variant: 'danger', text: errorText(e) });
                // Ответ мог потеряться после записи, а список счетов — устареть.
                reload();
                showTop();
            },
        );
    };

    return (
        <div ref={rootRef}>
            <ConnectionView
                connectionId={connectionId}
                name={name}
                canWrite={canWrite}
                card={data}
                loading={loading}
                error={card.error}
                onRetry={card.denied || card.notFound ? null : reload}
                notice={notice}
                onNoticeClose={() => setNotice(null)}
                token={token}
                pending={pending}
                busy={pending !== null || loading}
                onExport={({ id, name: organization }, allowed) => save(
                    { kind: 'export', id, allowed },
                    api.setExport(id, allowed),
                    allowed ? `${organization}: загрузка включена.` : `${organization}: загрузка выключена.`,
                )}
                onLink={({ id, number, money_account_id: linked }, moneyAccountId, importFrom) => save(
                    { kind: 'link', id },
                    api.setLink(id, moneyAccountId, importFrom),
                    linkNotice(number, linked, moneyAccountId),
                )}
                onReissue={() => setDialog('reissue')}
                onDisable={() => setDialog('disable')}
            />

            {dialog === 'reissue' && (
                <ConfirmDialog
                    text="Текущий токен сразу перестанет работать. Новый нужно будет вставить в обработку ВФ_Обмен."
                    confirmLabel="Перевыпустить"
                    busyLabel="Перевыпускаю…"
                    confirmClass="btn-primary"
                    onConfirm={() => api.reissue().then((issued) => {
                        setNotice(null);
                        setToken(issued);
                        reload();
                        showTop();
                    })}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog === 'disable' && (
                <ConfirmDialog
                    text="Токен будет отозван, обработка перестанет отправлять данные. Включить снова — перевыпуском токена."
                    confirmLabel="Отключить"
                    busyLabel="Отключаю…"
                    confirmClass="btn-danger"
                    onConfirm={() => api.disable().then(() => {
                        setToken(null);
                        setNotice({ variant: 'success', text: 'Подключение отключено, токен отозван.' });
                        reload();
                        showTop();
                    })}
                    onClose={() => setDialog(null)}
                />
            )}
        </div>
    );
}
