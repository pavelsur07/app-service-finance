import { Owner } from './Owner';
import { invitationToken } from './owner';
import { useEffect, useRef, useState } from 'react';
import { apiFetch, ApiError } from '@/api/client';
import { Portfolio } from './Portfolio';
import type { Cabinet, Command, Result } from './model';
interface UnlockProps {
    run: Command;
}
function Unlock({ run }: UnlockProps) {
    const [sent, set] = useState(false);
    return (
        <div className="mx-auto py-4 partner-unlock">
            <h2>Подтвердите вход</h2>
            <p>
                Код придёт на почту вашего профиля. Он действует пять минут. После пяти ошибок запросите
                новый.
            </p>
            {sent && (
                <form
                    className="d-flex gap-2 mb-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        void run('verify', { code: new FormData(e.currentTarget).get('code') }).catch(
                            () => {},
                        );
                    }}
                >
                    <input
                        autoComplete="one-time-code"
                        name="code"
                        aria-label="Код из письма"
                        className="form-control"
                        inputMode="numeric"
                        pattern="[0-9]{6}"
                        required
                        maxLength={6}
                    />
                    <button className="btn btn-primary">Войти</button>
                </form>
            )}
            <button
                className="btn"
                onClick={() =>
                    void run('code')
                        .then(() => set(true))
                        .catch(() => {})
                }
            >
                {sent ? 'Отправить повторно' : 'Получить код'}
            </button>
            <p className="text-secondary mt-3">
                Если вы забыли пароль, обратитесь в поддержку для сброса пароля.
            </p>
        </div>
    );
}
interface CabinetPageProps {
    switchCsrf: string;
}
export function CabinetPage({ switchCsrf }: CabinetPageProps) {
    const [token] = useState(() => invitationToken(location.hash));
    const [linked, highlight] = useState<string>(() => history.state?.partnerInvite ?? '');
    useEffect(() => {
        if (history.state?.partnerRefresh) history.replaceState(null, '');
        if (!token) return;
        void crypto.subtle
            .digest('SHA-256', new TextEncoder().encode(token))
            .then((hash) =>
                highlight(
                    Array.from(new Uint8Array(hash), (byte) => byte.toString(16).padStart(2, '0')).join(''),
                ),
            );
    }, [token]);
    const [data, set] = useState<Cabinet | null>(null);
    const [error, fail] = useState('');
    const [notice, notify] = useState<string>(() => history.state?.partnerRefresh ?? '');
    const [revision, bump] = useState(0);
    const [busy, working] = useState(false);
    const pending = useRef(false);
    const reload = () => bump((n) => n + 1);
    useEffect(() => {
        if (location.hash.startsWith('#invite=')) history.replaceState(null, '', '?view=owner');
        const controller = new AbortController();
        const { signal } = controller;
        apiFetch<Cabinet>('/api/partners' + location.search, { signal })
            .then((value) => {
                if (!signal.aborted) set(value);
            })
            .catch(() => {
                if (!signal.aborted) {
                    set(null);
                    fail('Кабинет недоступен. Проверьте вход и права доступа.');
                }
            });
        return () => controller.abort();
    }, [revision]);
    const run: Command = async (operation, body = {}) => {
        if (!data || pending.current) throw Error('Запрос уже выполняется');
        pending.current = true;
        working(true);
        fail('');
        notify('');
        try {
            const result = await apiFetch<Result>('/api/partners/' + operation, {
                method: 'POST',
                csrfToken: data.csrf,
                body: { operation, ...body },
            });
            if (!['preview', 'code', 'select'].includes(operation)) {
                const messages: Record<string, string> = {
                    verify: 'Вход подтверждён',
                    approve: 'Клиент подключён. Назначьте себя или сотрудника в разделе «Моя команда».',
                    acceptInbox: 'Приглашение принято',
                    invite: 'Приглашение отправлено. Ожидаем ответа.',
                    propose: 'Заявка отправлена. Доступ пока закрыт.',
                };
                if (['verify', 'assign', 'dismiss', 'terminate'].includes(operation)) {
                    history.replaceState(
                        {
                            partnerInvite: linked,
                            partnerRefresh: messages[operation] ?? 'Изменения сохранены',
                        },
                        '',
                    );
                    location.reload();
                    return result;
                }
                if (['acceptInbox', 'declineInbox'].includes(operation)) highlight('');
                notify(
                    'sent' in result && (body.send || operation === 'propose') && !result.sent
                        ? 'Сохранено в кабинете получателя. Уведомление на почту отправить не удалось.'
                        : (messages[operation] ?? 'Изменения сохранены'),
                );
                reload();
            }
            return result;
        } catch (e) {
            const code = e instanceof ApiError ? e.status : 0;
            if (code === 409 || (code === 403 && !['verify', 'preview'].includes(operation))) {
                set(null);
                reload();
            }
            fail(
                code === 429
                    ? 'Слишком много попыток. Попробуйте позже.'
                    : code === 409
                      ? 'Данные изменились. Проверьте актуальные права и повторите действие.'
                      : operation === 'verify'
                        ? 'Код неверен или истёк.'
                        : operation === 'propose' && code === 403
                          ? 'Не удалось создать заявку. Проверьте email руководителя, статус аутсорсера и выбранные компании.'
                          : code === 403
                            ? 'Недостаточно прав или доступ изменился.'
                            : 'Действие не выполнено. Проверьте данные и повторите попытку.',
            );
            throw e;
        } finally {
            pending.current = false;
            working(false);
        }
    };
    const mode = new URLSearchParams(location.search).get('view');
    const partner = data?.participant;
    const owner = Boolean(token) || mode === 'owner' || !partner;
    return (
        <section className="partners">
            <div className="d-flex align-items-center flex-wrap gap-3 mb-4">
                <h1 className="m-0 me-auto">{owner ? 'Мой аутсорсер' : 'Аутсорсинг'}</h1>
                {partner && owner && (
                    <a href="?view=clients" className="btn">
                        Клиенты
                    </a>
                )}
                {!owner && (
                    <a href="?view=owner" className="btn">
                        Мой аутсорсер
                    </a>
                )}
            </div>
            {error && (
                <div role="alert" className="alert alert-danger">
                    {error}{' '}
                    <button
                        className="btn btn-sm"
                        onClick={() => {
                            fail('');
                            reload();
                        }}
                    >
                        Обновить
                    </button>
                </div>
            )}
            {notice && (
                <p role="status" className="alert alert-info">
                    {notice}
                </p>
            )}
            {data ? (
                <fieldset className="card card-body" disabled={busy}>
                    {owner ? (
                        <>
                            {!data.verified && (
                                <>
                                    <p>
                                        Подтвердите почту, чтобы увидеть приглашения или подключить аутсорсера
                                        по email.
                                    </p>
                                    <Unlock run={run} />
                                </>
                            )}
                            {(data.verified || data.contract) && (
                                <Owner data={data} linked={linked} run={run} />
                            )}
                        </>
                    ) : data.locked ? (
                        <Unlock run={run} />
                    ) : (
                        <Portfolio data={data} run={run} switchCsrf={switchCsrf} />
                    )}
                </fieldset>
            ) : (
                !error && <p role="status">Загрузка…</p>
            )}
        </section>
    );
}
