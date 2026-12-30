import { useId, useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import type { PageProps } from '../operation/types';
import { fitMapping, mappingErrors } from './import';
import { API_URLS, IMPORT_ROUTES, importApi } from './import.api';
import type { MappingPageData } from './import.api';
import { ImportShell, ProblemCard } from './ImportShell';
import { MappingFields } from './MappingFields';
import { useImportStep } from './useImportStep';

/** Шаг «Колонки»: что в файле дата, сумма и остальное. */
export function MappingPage(props: PageProps): JSX.Element {
    const { resource, problem, refuse } = useImportStep<MappingPageData>(API_URLS.mapping, IMPORT_ROUTES.file);
    const [notice, setNotice] = useState<Notice | null>(null);
    const { data } = resource;

    return (
        <ImportShell title="Колонки файла" lead={data === null ? undefined : `${data.file_name} · ${data.account_name}`} actions={<a href={IMPORT_ROUTES.profiles} className="btn">Профили</a>} notice={notice} onNoticeClose={() => setNotice(null)}>
            {problem !== null ? <ProblemCard problem={problem} onReload={() => window.location.reload()} /> : (
                <LoadState resource={resource} skeleton={<BlockSkeleton label="Читаю файл" lines={8} />} resetHref={IMPORT_ROUTES.mapping} resetLabel="Открыть заново">
                    {(page) => <MappingForm key={page.import_key} {...props} page={page} refuse={refuse} onNotice={setNotice} />}
                </LoadState>
            )}
        </ImportShell>
    );
}

interface MappingFormProps extends PageProps {
    page: MappingPageData;
    refuse: (error: unknown) => boolean;
    onNotice: (notice: Notice | null) => void;
}

function MappingForm({ page, csrfToken, canWrite, refuse, onNotice }: MappingFormProps): JSX.Element {
    const api = useMemo(() => importApi(csrfToken), [csrfToken]);
    const [mapping, setMapping] = useState(() => fitMapping(page.mapping, page.columns).mapping);
    const [profiles, setProfiles] = useState(page.profiles);
    const [profileId, setProfileId] = useState('');
    const [profileName, setProfileName] = useState('');
    const [checked, setChecked] = useState(false);
    const [busy, setBusy] = useState<'next' | 'profile' | null>(null);
    const id = useId();
    const errors = mappingErrors(mapping);
    useReloadOnReturn(busy === 'next');

    const failed = (error: unknown): void => {
        setBusy(null);
        if (!refuse(error)) {
            onNotice({ variant: 'danger', text: errorText(error) });
            window.scrollTo({ top: 0 });
        }
    };
    const applyProfile = (chosen: string): void => {
        setProfileId(chosen);
        const profile = profiles.find((item) => item.id === chosen);
        if (profile === undefined) {
            return;
        }
        if (profile.mapping === null) {
            onNotice({ variant: 'danger', text: `Профиль «${profile.name}» повреждён. Откройте его в «Профилях» и сохраните заново.` });

            return;
        }
        const fitted = fitMapping(profile.mapping, page.columns);
        setMapping(fitted.mapping);
        onNotice(fitted.missing.length === 0 ? null : { variant: 'warning', text: `В файле нет колонок профиля «${profile.name}»: ${fitted.missing.join(', ')}.` });
    };
    const saveProfile = (): void => {
        setBusy('profile');
        onNotice(null);
        api.createProfile(profileName, mapping).then(({ id: created }) => {
            setBusy(null);
            // Без перечитывания страницы: оно на миг заблокировало бы форму.
            setProfiles((items) => [...items, { id: created, name: profileName.trim(), mapping }]);
            setProfileId(created);
            setProfileName('');
            onNotice({ variant: 'success', text: `Профиль «${profileName.trim()}» сохранён.` });
        }, failed);
    };
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        setChecked(true);
        if (busy !== null || Object.keys(errors).length > 0) {
            return;
        }
        setBusy('next');
        onNotice(null);
        api.saveMapping(page.import_key, mapping).then(() => window.location.assign(IMPORT_ROUTES.preview), failed);
    };

    return (
        <>
            <form className="card mb-3" noValidate onSubmit={submit}>
                <fieldset className="card-body" disabled={!canWrite || busy !== null}>
                    {profiles.length > 0 && (
                        <div className="mb-4">
                            <label className="form-label" htmlFor={`${id}-profile`}>Заполнить по профилю</label>
                            <select id={`${id}-profile`} className="form-select" value={profileId} onChange={(e) => applyProfile(e.target.value)}>
                                <option value="">— выбрать профиль —</option>
                                {profiles.map((profile) => <option key={profile.id} value={profile.id}>{profile.name}</option>)}
                            </select>
                        </div>
                    )}
                    <MappingFields mapping={mapping} columns={page.columns} errors={checked ? errors : {}} disabled={false} onChange={setMapping} />
                    <div className="mt-4">
                        <label className="form-label" htmlFor={`${id}-name`}>Сохранить колонки как профиль</label>
                        <div className="input-group">
                            <input id={`${id}-name`} className="form-control" maxLength={255} placeholder="Название профиля" value={profileName} onChange={(e) => setProfileName(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); } }} />
                            <button type="button" className="btn" disabled={profileName.trim() === ''} onClick={saveProfile}>{busy === 'profile' ? 'Сохраняю…' : 'Сохранить'}</button>
                        </div>
                        <div className="form-hint">Пригодится для следующих файлов с теми же колонками.</div>
                    </div>
                </fieldset>
                <div className="card-footer d-flex justify-content-between gap-2">
                    <a href={IMPORT_ROUTES.file} className="btn">Другой файл</a>
                    {canWrite && <button type="submit" className="btn btn-primary" disabled={busy !== null}>{busy === 'next' ? 'Сохраняю…' : 'Далее'}</button>}
                </div>
            </form>
            <div className="card">
                <div className="card-header"><h2 className="card-title">Первые строки файла</h2></div>
                <div className="table-responsive position-relative">
                    <table className="table card-table">
                        <thead><tr>{page.columns.map((column, i) => <th key={i}>{column}</th>)}</tr></thead>
                        <tbody>
                            {page.rows.length === 0 && <tr><td colSpan={page.columns.length} className="text-center text-secondary">В файле нет строк с данными</td></tr>}
                            {page.rows.map((row, i) => <tr key={i}>{row.map((cell, j) => <td key={j}>{cell}</td>)}</tr>)}
                        </tbody>
                    </table>
                </div>
            </div>
        </>
    );
}
