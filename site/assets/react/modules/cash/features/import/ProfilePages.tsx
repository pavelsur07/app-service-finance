import { FieldError } from '@/react/shared/ui/FieldError';
import { useId, useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError } from '@/api/client';
import { cn } from '@/react/shared/lib/cn';
import { leaveNotice, useNextNotice } from '@/react/shared/lib/nextNotice';
import { useLeaveGuard } from '@/react/shared/lib/useLeaveGuard';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { useResource } from '@/react/shared/lib/useResource';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import type { OperationPageProps, PageProps } from '../operation/types';
import { dateTimeRu } from '../operations-pages/format';
import { PagedTable } from '../operations-pages/PagedTable';
import { usePagedList } from '../operations-pages/usePagedList';
import { EMPTY_MAPPING } from './import';
import { API_URLS, IMPORT_ROUTES, importApi } from './import.api';
import type { Profile, ProfileList } from './import.api';
import { ImportShell } from './ImportShell';
import { MappingFields } from './MappingFields';

/** «Профили импорта»: сохранённые наборы колонок. */
export function ProfilesPage({ csrfToken, canWrite }: PageProps): JSX.Element {
    const list = usePagedList<ProfileList>(API_URLS.profiles);
    const api = useMemo(() => importApi(csrfToken), [csrfToken]);
    const arrived = useNextNotice();
    const [notice, setNotice] = useState<Notice | null>(arrived === null ? null : { variant: 'success', text: arrived });
    const [removing, setRemoving] = useState<Profile | null>(null);

    return (
        <ImportShell
            title="Профили импорта"
            lead="Какие колонки файла чему соответствуют. Профиль выбирают на шаге «Колонки файла»."
            actions={<><a href={IMPORT_ROUTES.file} className="btn">Импорт из файла</a>{canWrite && <a href={IMPORT_ROUTES.newProfile} className="btn btn-primary">Добавить профиль</a>}</>}
            notice={notice}
            onNoticeClose={() => setNotice(null)}
        >
            <div className="card">
                <PagedTable
                    list={list}
                    loadingLabel="Загружаю профили"
                    empty="Профилей ещё нет"
                    head={() => <tr><th>Название</th><th>Обновлён</th><th><span className="visually-hidden">Действия</span></th></tr>}
                    rows={(data) => data.items.map((profile) => (
                        <tr key={profile.id}>
                            <td className="text-break"><a href={IMPORT_ROUTES.editProfile(profile.id)}>{profile.name}</a></td>
                            <td className="text-nowrap">{dateTimeRu(profile.updated_at)}</td>
                            <td className="text-end">{canWrite && <button type="button" className="btn btn-sm" aria-label={`Удалить профиль ${profile.name}`} onClick={() => setRemoving(profile)}>Удалить</button>}</td>
                        </tr>
                    ))}
                />
            </div>
            {removing !== null && (
                <ConfirmDialog
                    title="Удалить профиль?"
                    text={`Профиль «${removing.name}» будет удалён. Загруженные операции не изменятся.`}
                    confirmLabel="Удалить"
                    busyLabel="Удаляю…"
                    confirmClass="btn-danger"
                    onConfirm={() => api.deleteProfile(removing.id).then(() => {
                        setNotice({ variant: 'success', text: 'Профиль удалён.' });
                        list.resource.reload();
                    })}
                    onClose={() => setRemoving(null)}
                />
            )}
        </ImportShell>
    );
}

export function NewProfilePage(props: PageProps): JSX.Element {
    return <ProfileEditor {...props} profile={null} />;
}

export function EditProfilePage(props: OperationPageProps): JSX.Element {
    const resource = useResource<Profile>(API_URLS.profile(props.id));

    return resource.data !== null ? <ProfileEditor {...props} profile={resource.data} /> : (
        <ImportShell title="Профиль импорта">
            <LoadState resource={resource} skeleton={<BlockSkeleton label="Загружаю профиль" lines={6} />} resetHref={IMPORT_ROUTES.profiles} notFound={{ href: IMPORT_ROUTES.profiles, label: 'К списку профилей' }}>
                {() => null}
            </LoadState>
        </ImportShell>
    );
}

function ProfileEditor({ profile, csrfToken, canWrite }: PageProps & { profile: Profile | null }): JSX.Element {
    const api = useMemo(() => importApi(csrfToken), [csrfToken]);
    const [initial] = useState({ name: profile?.name ?? '', mapping: profile?.mapping ?? EMPTY_MAPPING });
    const [name, setName] = useState(initial.name);
    const [mapping, setMapping] = useState(initial.mapping);
    const [nameError, setNameError] = useState<string | null>(null);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [saving, setSaving] = useState(false);
    const id = useId();
    const allowLeave = useLeaveGuard(canWrite && JSON.stringify({ name, mapping }) !== JSON.stringify(initial));
    useReloadOnReturn(saving);

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (saving) {
            return;
        }
        if (name.trim() === '') {
            setNameError('Укажите название профиля.');
            document.getElementById(id)?.focus();

            return;
        }
        setSaving(true);
        setNotice(null);
        (profile === null ? api.createProfile(name, mapping).then(() => undefined) : api.updateProfile(profile.id, name, mapping)).then(
            () => {
                leaveNotice(`Профиль «${name.trim()}» сохранён.`);
                allowLeave();
                window.location.assign(IMPORT_ROUTES.profiles);
            },
            (error: unknown) => {
                setSaving(false);
                const field = error instanceof ApiError ? error.fields?.name : undefined;
                setNameError(field ?? null);
                setNotice(field === undefined ? { variant: 'danger', text: errorText(error) } : null);
            },
        );
    };

    return (
        <ImportShell title={profile === null ? 'Новый профиль импорта' : 'Профиль импорта'} lead="Впишите заголовки колонок так, как они указаны в файле." notice={notice} onNoticeClose={() => setNotice(null)}>
            <form className="card" noValidate onSubmit={submit}>
                <fieldset className="card-body" disabled={!canWrite || saving}>
                    <div className="mb-4">
                        <label className="form-label required" htmlFor={id}>Название</label>
                        <input
                            id={id}
                            className={cn('form-control', nameError !== null && 'is-invalid')}
                            maxLength={255}
                            value={name}
                            aria-invalid={nameError === null ? undefined : true}
                            aria-describedby={nameError === null ? undefined : `${id}-error`}
                            onChange={(e) => { setName(e.target.value); setNameError(null); }}
                        />
                        {nameError !== null && <FieldError id={`${id}-error`}>{nameError}</FieldError>}
                    </div>
                    <MappingFields mapping={mapping} columns={null} errors={{}} disabled={false} onChange={setMapping} />
                </fieldset>
                <div className="card-footer d-flex justify-content-end gap-2">
                    <a href={IMPORT_ROUTES.profiles} className="btn">{canWrite ? 'Отмена' : 'Назад'}</a>
                    {canWrite && <button type="submit" className="btn btn-primary" disabled={saving}>{saving ? 'Сохраняю…' : 'Сохранить'}</button>}
                </div>
            </form>
        </ImportShell>
    );
}
