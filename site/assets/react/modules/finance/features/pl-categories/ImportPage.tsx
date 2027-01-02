import { ReferenceField } from '@/react/shared/reference-picker';
import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import { ApiError } from '@/api/client';
import { leaveNotice, useArrivedNotice } from '@/react/shared/lib/nextNotice';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { useResource } from '@/react/shared/lib/useResource';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { CategoryShell } from './CategoryShell';
import { importedText } from './importPlan';
import { CreatedRows, ImportPreviewCard, Similar } from './ImportPreviewCard';
import { API_URLS, applyImport, applyMarketplace, previewFile, ROUTES } from './plCategories.api';
import type { ImportApplyRequest, ImportOptions, ImportPreview, MarketplacePlan, PlCategoriesPageProps } from './plCategories.types';

const HERE = { href: ROUTES.import, label: 'К импорту' };

/** Итог для списка; `warning` — импорт прошёл, но формулы нужно проверить. */
interface Done {
    text: string;
    warning?: boolean;
}

/** Применение: одно за раз; кнопки остаются выключенными до ухода на список. */
interface Applying {
    busy: boolean;
    run: (request: () => Promise<Done>, refused: () => void) => void;
}

/** «Импорт категорий ОПиУ»: из базового шаблона, другой компании или файла. Предпросмотр шаблона и компании — по адресу страницы. */
export function ImportPage(props: PlCategoriesPageProps): JSX.Element {
    const { canWrite, csrfToken, source, sourceCompanyId } = props;
    const [notice, setNotice] = useState<Notice | null>(useArrivedNotice());
    const [busy, setBusy] = useState(false);
    const [file, setFile] = useState<ImportPreview | null>(null);
    const options = useResource<ImportOptions>(API_URLS.import);
    useReloadOnReturn(busy);

    const applying: Applying = {
        busy,
        run: (request, refused) => {
            if (busy) {
                return;
            }
            setBusy(true);
            setNotice(null);
            request().then(
                ({ text, warning }) => {
                    leaveNotice(text, warning === true ? 'warning' : 'success');
                    window.location.assign(ROUTES.index);
                },
                (error: unknown) => {
                    setNotice({ variant: 'danger', text: errorText(error, 'Не удалось выполнить импорт. Попробуйте ещё раз.') });
                    setBusy(false);
                    // Кнопка — под длинным предпросмотром, сообщение — вверху.
                    window.scrollTo({ top: 0 });
                    // Отказ по содержанию: дерево изменилось, прежний план повторять незачем.
                    if (error instanceof ApiError && error.status === 422) {
                        refused();
                    }
                },
            );
        },
    };
    const importBy = (body: ImportApplyRequest, refused: () => void): void => applying.run(() => applyImport(body, csrfToken).then((result) => ({ text: importedText(result), warning: result.unresolvedFormulaCodes.length > 0 })), refused);

    return (
        <CategoryShell title="Импорт категорий ОПиУ" notice={notice} onNoticeClose={() => setNotice(null)} actions={<a href={ROUTES.index} className="btn">К списку</a>}>
            {!canWrite && <div className="alert alert-info">Импортировать статьи могут сотрудники с правом изменять финансы.</div>}
            <LoadState resource={options} resetHref={ROUTES.import} notFound={HERE} skeleton={<BlockSkeleton label="Загружаю источники" lines={6} />}>
                {(data) => (
                    <>
                        <TemplateCard options={data} />
                        {data.universal && <MarketplaceCard shown={source === 'marketplace'} canWrite={canWrite} csrfToken={csrfToken} applying={applying} />}
                        {!data.universal && source === 'marketplace' && <div className="alert alert-secondary">Статьи маркетплейса добавляются только к дереву профиля «Базовый».</div>}
                        <CompanyCard options={data} selected={sourceCompanyId} />
                    </>
                )}
            </LoadState>
            <FileCard canWrite={canWrite} csrfToken={csrfToken} disabled={busy} onPreview={setFile} />

            {file !== null
                ? (
                    <ImportPreviewCard
                        key={file.keep?.fingerprint ?? file.update?.fingerprint}
                        source={`файл ${file.fileName ?? ''}`}
                        preview={file}
                        canWrite={canWrite}
                        applying={busy}
                        onApply={(updateExisting, plan) => importBy({ source: 'file', payload: file.payload, sourceCompanyId: null, updateExisting, fingerprint: plan.fingerprint }, () => setFile(null))}
                    />
                )
                : source === 'template'
                    ? <SourcePreview url={API_URLS.previewTemplate} title="базовый шаблон" template canWrite={canWrite} busy={busy} onApply={(_, refused) => importBy({ source: 'template', payload: null, sourceCompanyId: null, updateExisting: false, fingerprint: null }, refused)} />
                    : sourceCompanyId !== '' && source === '' && (
                        <SourcePreview
                            url={API_URLS.previewCompany(sourceCompanyId)}
                            title={`компания ${options.data?.sources.find((item) => item.id === sourceCompanyId)?.name ?? ''}`}
                            canWrite={canWrite}
                            busy={busy}
                            onApply={(plan, refused) => importBy({ source: 'company', payload: null, sourceCompanyId, ...plan }, refused)}
                        />
                    )}
        </CategoryShell>
    );
}

interface SourcePreviewProps {
    url: string;
    title: string;
    template?: boolean;
    canWrite: boolean;
    busy: boolean;
    onApply: (plan: { updateExisting: boolean; fingerprint: string }, refused: () => void) => void;
}

function SourcePreview({ url, title, template = false, canWrite, busy, onApply }: SourcePreviewProps): JSX.Element {
    const preview = useResource<ImportPreview>(url);

    return (
        <LoadState resource={preview} resetHref={ROUTES.import} resetLabel={HERE.label} notFound={HERE} skeleton={<BlockSkeleton label="Считаю предпросмотр" lines={6} />}>
            {(data) => (
                <ImportPreviewCard
                    key={data.update?.fingerprint ?? data.keep?.fingerprint}
                    source={title}
                    template={template}
                    preview={data}
                    canWrite={canWrite}
                    applying={busy}
                    onApply={(updateExisting, plan) => onApply({ updateExisting, fingerprint: plan.fingerprint }, preview.reload)}
                />
            )}
        </LoadState>
    );
}

function TemplateCard({ options }: { options: ImportOptions }): JSX.Element {
    const { origin } = options;

    return (
        <section className="card mb-3" aria-label="Базовый шаблон ОПиУ">
            <div className="card-body">
                <h2 className="card-title">Базовый шаблон ОПиУ</h2>
                <p className="text-secondary">
                    {options.universal
                        ? `Стандартное дерево статей профиля «${options.profileLabel}»: выручка, себестоимость, валовая прибыль и маржа, операционные расходы, EBITDA и чистая прибыль. `
                        : 'Стандартное дерево статей: выручка, прямые расходы, маржинальность CM1–CM3, склад и удержания МП, косвенные расходы, EBITDA и чистая прибыль. Коды статей совпадают с шаблоном маппинга затрат маркетплейсов — после переноса затраты разносятся по статьям автоматически ночью. '}
                    Добавляются только недостающие статьи, существующие не меняются. Если у вас своё дерево, сначала сопоставьте свои статьи со статьями шаблона — иначе
                    шаблон не встанет вторым деревом рядом и откажет.
                </p>
                <p className="text-secondary small" data-template-origin>
                    {origin === null
                        ? 'Происхождение дерева не записано: оно создано до учёта шаблонов или вручную.'
                        : `Дерево из шаблона «${origin.profileLabel}»${origin.marketplace ? ' со статьями маркетплейса' : ''} (последнее применение ${formatDateRu(origin.appliedAt)}). Шаблон другого профиля к нему не применяется.`}
                </p>
                <div className="btn-list">
                    <a href={ROUTES.importTemplate} className="btn btn-primary">Показать предпросмотр</a>
                    <a href={ROUTES.mapping} className="btn">Сопоставить с шаблоном</a>
                </div>
            </div>
        </section>
    );
}

function MarketplaceCard({ shown, canWrite, csrfToken, applying }: { shown: boolean; canWrite: boolean; csrfToken: string; applying: Applying }): JSX.Element {
    return (
        <section className="card mb-3" aria-label="Статьи маркетплейса">
            <div className="card-body">
                <h2 className="card-title">Статьи маркетплейса</h2>
                <p className="text-secondary">
                    Для продаж на маркетплейсах: выручка маркетплейса, комиссия, логистика возвратов, склад и удержания, продвижение, услуги фулфилмента — с теми кодами,
                    которые ждут правила разнесения затрат и продаж маркетплейсов. Выручка маркетплейса войдёт в «Выручку», его расходы — в EBITDA: формулы этих итогов
                    заменятся. Свои статьи и изменённые вами формулы не трогаются.
                </p>
                {shown ? <MarketplacePreview canWrite={canWrite} csrfToken={csrfToken} applying={applying} /> : <a href={ROUTES.importMarketplace} className="btn">Показать, что добавится</a>}
            </div>
        </section>
    );
}

function MarketplacePreview({ canWrite, csrfToken, applying }: { canWrite: boolean; csrfToken: string; applying: Applying }): JSX.Element {
    const plan = useResource<MarketplacePlan>(API_URLS.marketplace);
    const apply = (): void => applying.run(() => applyMarketplace(csrfToken).then((done) => ({ text: done.empty
        ? 'Статьи маркетплейса уже есть — добавлять нечего.'
        : `Добавлено статей: ${done.plan.created.length}. Итоги с ними: ${done.formulaChanges.map((item) => item.name).join(', ') || 'без изменений'}.` })), plan.reload);

    return (
        <LoadState resource={plan} resetHref={ROUTES.import} resetLabel={HERE.label} notFound={HERE} skeleton={<BlockSkeleton label="Считаю предпросмотр" />}>
            {(data) => (data.empty
                ? <div className="alert alert-secondary mb-0" role="status">Статьи маркетплейса уже есть — добавлять нечего.</div>
                : (
                    <>
                        <p>Будет создано статей: <strong>{data.plan.created.length}</strong></p>
                        {data.formulaChanges.length > 0 && (
                            <>
                                <p className="mb-1">Итоги, в которые войдут статьи маркетплейса:</p>
                                <ul>{data.formulaChanges.map((item) => <li key={item.name} className="text-break">{item.name}: <code>{item.from}</code> → <code>{item.to}</code></li>)}</ul>
                            </>
                        )}
                        <Similar plan={data.plan} />
                        <CreatedRows rows={data.plan.created} />
                        {canWrite && <button type="button" className="btn btn-primary" disabled={applying.busy} onClick={apply}>Добавить статьи маркетплейса</button>}
                    </>
                ))}
        </LoadState>
    );
}

function CompanyCard({ options, selected }: { options: ImportOptions; selected: string }): JSX.Element {
    const [company,setCompany]=useState(selected);
    const id = useId();

    return (
        <section className="card mb-3" aria-label="Из другой компании">
            <div className="card-body">
                <h2 className="card-title">Из другой компании</h2>
                {options.sources.length === 0
                    ? <p className="text-secondary mb-0">Нет других компаний, к которым у вас есть доступ.</p>
                    : (
                        <form method="get" action={ROUTES.import} className="vf-reference-grid align-items-end">
                            <div>
                                <label className="form-label" htmlFor={id}>Компания-источник</label>
                                <ReferenceField
                                    items={options.sources}
                                    name="sourceCompanyId"
                                    buttonProps={{ id }}
                                    value={company}
                                    placeholder="Выберите компанию"
                                    onChange={setCompany}
                                />
                            </div>
                            <div className="col-auto"><button type="submit" disabled={!options.sources.some(c=>c.id===company)} className="btn btn-primary">Показать предпросмотр</button></div>
                        </form>
                    )}
            </div>
        </section>
    );
}

function FileCard({ canWrite, csrfToken, disabled, onPreview }: { canWrite: boolean; csrfToken: string; disabled: boolean; onPreview: (preview: ImportPreview | null) => void }): JSX.Element {
    const [file, setFile] = useState<File | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const id = useId();
    const choose = (next: File | null): void => {
        setFile(next);
        setError(null);
        onPreview(null);
    };
    const show = (event: FormEvent): void => {
        event.preventDefault();
        if (busy || file === null) {
            return;
        }
        setBusy(true);
        setError(null);
        onPreview(null);
        previewFile(file, csrfToken).then(onPreview, (e: unknown) => setError(errorText(e, 'Не удалось загрузить файл. Попробуйте ещё раз.'))).finally(() => setBusy(false));
    };

    return (
        <form className="card mb-3" aria-label="Из файла" onSubmit={show}>
            <div className="card-body">
                <h2 className="card-title">Из файла</h2>
                <p className="text-secondary">Файл выгружается кнопкой «Выгрузить в файл» на экране категорий той компании, откуда переносим. Так дерево можно перенести и в другой аккаунт.</p>
                {error !== null && <div className="alert alert-danger" role="alert">{error}</div>}
                <fieldset className="vf-reference-grid align-items-end" disabled={!canWrite || disabled || busy}>
                    <div className="col-sm-auto">
                        <label className="form-label" htmlFor={id}>Файл выгрузки (JSON, до 1 МБ)</label>
                        {/* Сброс при клике: иначе исправленный файл с тем же именем браузер не отдаст. */}
                        <input id={id} type="file" className="form-control" accept="application/json,.json" required onClick={(e) => { e.currentTarget.value = ''; choose(null); }} onChange={(e) => choose(e.target.files?.[0] ?? null)} />
                    </div>
                    <div className="col-auto"><button type="submit" className="btn btn-primary">{busy ? 'Проверяю…' : 'Показать предпросмотр'}</button></div>
                </fieldset>
            </div>
        </form>
    );
}
