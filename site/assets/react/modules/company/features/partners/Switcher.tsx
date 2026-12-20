import { useState } from 'react';
import { apiFetch } from '@/api/client';
import type { Result } from '@/react/modules/company/features/partners/model';

interface Company {
    company: string;
    name: string;
}
interface ClientCompany extends Company {
    scope: string;
    client: string;
}
interface Props {
    own: Company[];
    member: Company[];
    clients: ClientCompany[];
    active: string;
    action: string;
    edit: boolean;
    csrf: string;
    switchCsrf: string;
}

export function Switcher({ own, member, clients, active, action, edit, csrf, switchCsrf }: Props) {
    const [busy, setBusy] = useState(false);
    const [error, fail] = useState(false);
    async function select(client: ClientCompany) {
        setBusy(true);
        fail(false);
        try {
            const result = await apiFetch<Result>('/api/partners/select', {
                method: 'POST',
                csrfToken: csrf,
                body: { operation: 'select', company: client.company, scope: client.scope },
            });
            if (!('url' in result)) throw Error('Нет адреса компании');
            location.assign(result.url);
        } catch {
            fail(true);
            setBusy(false);
        }
    }
    return (
        <form action={action} method="post">
            <input type="hidden" name="_token" value={switchCsrf} />
            {edit && <input type="hidden" name="returnTo" value="company_edit" />}
            <select
                className="form-select"
                name="company_id"
                aria-label="Переключить компанию"
                defaultValue={active}
                disabled={busy}
                onChange={(event) => {
                    const field = event.currentTarget;
                    const client = clients.find((c) => c.scope === field.value);
                    if (client) {
                        field.value = active;
                        void select(client);
                    } else if ([...own, ...member].some((c) => c.company === field.value)) {
                        field.form?.requestSubmit();
                    }
                }}
            >
                {!active && (
                    <option value="" disabled>
                        Выберите компанию
                    </option>
                )}
                <optgroup label="Мои компании">
                    {own.map((item) => (
                        <option key={item.company} value={item.company}>
                            {item.name}
                        </option>
                    ))}
                </optgroup>
                {member.length > 0 && (
                    <optgroup label="Участник">
                        {member.map((item) => (
                            <option key={item.company} value={item.company}>
                                {item.name}
                            </option>
                        ))}
                    </optgroup>
                )}
                <optgroup label="Компании клиентов">
                    {clients.map((item) => (
                        <option key={item.scope} value={item.scope}>
                            {item.name} · {item.client}
                        </option>
                    ))}
                </optgroup>
            </select>
            {error && (
                <div role="alert">
                    Проверьте доступ в разделе <a href="/partners?view=companies">Аутсорсинг</a>.
                </div>
            )}
        </form>
    );
}
