import { useEffect, useMemo, useRef, useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { cardUrl, connectionApi } from './connection.api';
import type { ConnectionCard, ConnectionPageProps, IssuedToken, Pending } from './connection.types';
import { ConnectionView } from './ConnectionView';

/** Остров «Подключение 1С»: карточка из `/api/onec/connections/{id}`, после каждого действия перечитывается. */
export function ConnectionWidget({ connectionId, name, canWrite, csrfToken }: ConnectionPageProps): JSX.Element {
    const [page, setPage] = useState(1);
    const card = useResource<ConnectionCard>(cardUrl(connectionId) + (page > 1 ? `?discrepancies_page=${page}` : ''));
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
                page={page}
                onPage={setPage}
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
                onAuto={(org, kind, allowed) => save({ kind: 'auto', id: org }, api.auto(org, kind, allowed),
                    allowed ? 'Контроль автообмена включён.' : 'Контроль автообмена выключен.')}
                onDecision={(item, decision) => api.decide(item, decision).then(() => {
                    setNotice({ variant: 'success', text: 'Решение сохранено.' });
                    reload();
                })}
                onExport={({ id, name: organization }, allowed) => save(
                    { kind: 'export', id, allowed },
                    api.setExport(id, allowed),
                    allowed ? `${organization}: загрузка включена.` : `${organization}: загрузка выключена.`,
                )}
                onLink={({ id, number }, moneyAccountId) => save(
                    { kind: 'link', id },
                    api.setLink(id, moneyAccountId),
                    moneyAccountId === null ? `Привязка счёта ${number} снята.` : `Счёт ${number} привязан.`,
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
