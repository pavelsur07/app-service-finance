import { byPath } from '@/react/shared/reference-picker/sources';
import { ReferenceCell } from '@/react/shared/reference-picker';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError } from '@/api/client';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { useResource } from '@/react/shared/lib/useResource';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { CategoryShell } from './CategoryShell';
import { API_URLS, ROUTES, saveMapping } from './plCategories.api';
import type { PlCategoriesPageProps, TemplateMapping } from './plCategories.types';

const IMPORT = { href: ROUTES.import, label: 'К импорту' };

/** «Сопоставить с шаблоном»: своей статье присваивается код статьи шаблона. */
export function TemplateMappingPage({ canWrite, csrfToken }: PlCategoriesPageProps): JSX.Element {
    const mapping = useResource<TemplateMapping>(API_URLS.mapping);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [saving, setSaving] = useState(false);
    useReloadOnReturn(saving);

    const save = (map: Record<string, string>): void => {
        if (saving) {
            return;
        }
        if (Object.keys(map).length === 0) {
            setNotice({ variant: 'warning', text: 'Не выбрано ни одной статьи.' });

            return;
        }
        setSaving(true);
        setNotice(null);
        saveMapping(map, csrfToken).then(
            ({ bound }) => {
                leaveNotice(`Сопоставлено статей: ${bound}. Проверьте, что добавит шаблон.`);
                window.location.assign(ROUTES.importTemplate);
            },
            (error: unknown) => {
                setNotice({ variant: 'danger', text: errorText(error, 'Не удалось сопоставить статьи. Попробуйте ещё раз.') });
                setSaving(false);
                window.scrollTo({ top: 0 });
                if (error instanceof ApiError && error.status === 422) {
                    mapping.reload();
                }
            },
        );
    };

    return (
        <CategoryShell title="Сопоставить с шаблоном ОПиУ" notice={notice} onNoticeClose={() => setNotice(null)} actions={<a href={ROUTES.import} className="btn">К импорту</a>}>
            <LoadState resource={mapping} resetHref={ROUTES.mapping} notFound={IMPORT} skeleton={<BlockSkeleton label="Загружаю шаблон" lines={8} />}>
                {(data) => <MappingForm mapping={data} canWrite={canWrite} saving={saving} onSave={save} />}
            </LoadState>
        </CategoryShell>
    );
}

function MappingForm({ mapping, canWrite, saving, onSave }: { mapping: TemplateMapping; canWrite: boolean; saving: boolean; onSave: (map: Record<string, string>) => void }): JSX.Element {
    /** Только правки пользователя: остальное — подсказка по похожему названию. */
    const [picked, setPicked] = useState<Record<string, string>>({});
    const valueOf = (row: TemplateMapping['rows'][number]): string => {
        const value = picked[row.code] ?? row.suggestedId ?? '';

        // После перечитывания выбранной статьи может уже не быть среди подходящих.
        return row.candidates.some((item) => item.id === value) ? value : '';
    };
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        onSave(Object.fromEntries(mapping.rows.map((row) => [row.code, valueOf(row)]).filter(([, id]) => id !== '')));
    };

    return (
        <form className="card" onSubmit={submit}>
            <div className="card-body">
                <p className="text-secondary">
                    Укажите, какая ваша статья соответствует статье шаблона «{mapping.profileLabel}». Статье присвоится код шаблона; название, место в дереве и данные не
                    меняются. После этого «Базовый шаблон ОПиУ» добавит только недостающие статьи — второго дерева рядом с вашим не будет. Выбрать можно статью без кода
                    того же типа.
                </p>
                <dl className="row g-3 mb-0">
                    <div className="col-auto"><dt className="text-secondary fw-normal">Уже есть по коду</dt><dd className="h2 mb-0">{mapping.matchedCount} из {mapping.templateCount}</dd></div>
                    <div className="col-auto"><dt className="text-secondary fw-normal">Не сопоставлено</dt><dd className="h2 mb-0">{mapping.rows.length}</dd></div>
                </dl>
                {mapping.rows.length === 0 && <div className="alert alert-secondary mt-3 mb-0" role="status">Все статьи шаблона уже есть у компании — сопоставлять нечего.</div>}
            </div>
            {mapping.rows.length > 0 && (
                <fieldset disabled={!canWrite || saving}>
                    <div className="table-responsive">
                        <table className="table table-vcenter card-table">
                            <thead><tr><th scope="col">Статья шаблона</th><th scope="col">Код</th><th scope="col">Ваша статья</th></tr></thead>
                            <tbody>
                                {mapping.rows.map((row) => (
                                    <tr key={row.code}>
                                        <td>{row.path}</td>
                                        <td><code>{row.code}</code></td>
                                        <td>
                                            {row.candidates.length === 0
                                                ? <span className="text-secondary">нет статей этого типа без кода — шаблон её добавит</span>
                                                : (
                                                    <ReferenceCell
                                                        items={row.candidates.map((item) => byPath(item.id, item.path))}
                                                        buttonProps={{ 'aria-label': `Ваша статья для ${row.path}` }}
                                                        value={valueOf(row)}
                                                        placeholder="Не сопоставлять, шаблон добавит"
                                                        allLabel="Не сопоставлять, шаблон добавит"
                                                        onChange={(id) => setPicked((current) => ({ ...current, [row.code]: id }))}
                                                    />
                                                )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {canWrite && <div className="card-footer text-end"><button type="submit" className="btn btn-primary">{saving ? 'Сохраняю…' : 'Сопоставить'}</button></div>}
                </fieldset>
            )}
        </form>
    );
}
