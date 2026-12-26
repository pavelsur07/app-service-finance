import type { FormEvent } from 'react';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { clip } from '@/react/shared/format/clip';
import { Pagination } from '@/react/shared/ui/Pagination';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { searchCounterparties } from '@/react/shared/lib/searchCounterparties';
import type { AliasPreviewResult, MerchantAlias, MerchantAliases } from '../common/autoRules.api';
import { LoadState } from '../common/LoadState';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { PageHeader } from '../common/PageHeader';
import { PreviewImpact } from '../common/PreviewImpact';
import { ROUTES } from '../common/routes';
import type { Resource } from '@/react/shared/lib/useResource';

const COLUMNS = ['Название в выписке', 'Контрагент', 'Распознавание'] as const;
const NO_ITEMS: readonly PickerItem[] = [];

/** Ключ строки привязки: у неоднозначного названия несколько контрагентов. */
export const aliasKey = (row: MerchantAlias): string => `${row.normalized_name}/${row.counterparty_id}`;

export type AliasBusy =
    | { kind: 'preview' }
    | { kind: 'link' }
    | { kind: 'unlink-preview'; key: string }
    | { kind: 'unlink'; key: string };

export interface MerchantAliasesViewProps {
    canWrite: boolean;
    notice: Notice | null;
    onNoticeClose: () => void;
    merchant: string;
    onMerchant: (value: string) => void;
    counterparty: PickerItem | null;
    onCounterparty: (item: PickerItem | null) => void;
    /** Отказ сервера по форме привязки (422) — под формой. */
    formError: string | null;
    preview: AliasPreviewResult | null;
    /** Запрос в полёте: все кнопки выключены, у нажатой — «…ю…». */
    busy: AliasBusy | null;
    resource: Resource<MerchantAliases>;
    pageHref: (page: number) => string;
    onPage: (page: number) => void;
    onPreview: () => void;
    onLink: () => void;
    onUnlinkPreview: (row: MerchantAlias) => void;
    onUnlink: (row: MerchantAlias) => void;
}

/** Бывший `merchant_aliases.html.twig`, только пропсы. */
export function MerchantAliasesView(props: MerchantAliasesViewProps): JSX.Element {
    const { busy, canWrite } = props;
    const previewing = busy?.kind === 'preview' || busy?.kind === 'unlink-preview';
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        props.onPreview();
    };

    return (
        <>
            <PageHeader title="Продавцы в выписках" actions={<a href={ROUTES.index()} className="btn btn-outline-secondary">Автоправила ДДС</a>} />
            <div className="container-xl mt-3" data-merchant-aliases>
                <NoticeBar notice={props.notice} onClose={props.onNoticeClose} />
                {canWrite && (
                    <div className="card mb-3">
                        <div className="card-body">
                            <p className="text-secondary">Привязка помогает автоправилам определить продавца при расчёте. Она применяется к операциям без явного контрагента.</p>
                            <form onSubmit={submit} noValidate>
                                {props.formError !== null && <div className="alert alert-danger" role="alert">{props.formError}</div>}
                                <div className="row">
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label required" htmlFor="merchant-alias-name">Название продавца в выписке</label>
                                        <input id="merchant-alias-name" name="merchant" className="form-control" maxLength={160} required value={props.merchant} onChange={(e) => props.onMerchant(e.target.value)} />
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <div className="form-label required">Контрагент</div>
                                        {/* Поиск контрагента — как пилюля «Контрагент» в «Операциях ДДС». TODO(ds): поле-пикер формы вместо пилюли фильтра. */}
                                        <div>
                                            <FilterPill label={props.counterparty ? clip(props.counterparty.label) : 'Выберите контрагента'} active={props.counterparty !== null} dialogLabel="Выбор контрагента">
                                                {(close) => (
                                                    <ListPicker
                                                        items={NO_ITEMS}
                                                        selectedId={props.counterparty?.id ?? ''}
                                                        allLabel="Не выбран"
                                                        onSelect={(item) => { close(); props.onCounterparty(item); }}
                                                        search={{
                                                            placeholder: 'Название или ИНН',
                                                            ariaLabel: 'Найти контрагента по названию или ИНН',
                                                            emptyText: 'Никого не нашли. Проверьте название или ИНН.',
                                                            hint: 'Начните вводить название или ИНН',
                                                            load: searchCounterparties,
                                                        }}
                                                    />
                                                )}
                                            </FilterPill>
                                        </div>
                                    </div>
                                </div>
                                <div className="btn-list">
                                    <button type="submit" className="btn btn-outline-primary" disabled={busy !== null}>{busy?.kind === 'preview' ? 'Проверяю…' : 'Проверить влияние'}</button>
                                    <button type="button" className="btn btn-primary" disabled={busy !== null} onClick={props.onLink}>{busy?.kind === 'link' ? 'Привязываю…' : 'Привязать'}</button>
                                </div>
                            </form>
                        </div>
                    </div>
                )}

                {previewing && <p className="text-secondary" role="status">Проверяю влияние на операциях за шесть месяцев…</p>}
                {props.preview !== null && (
                    <div data-merchant-impact>
                        {props.preview.ambiguous && (
                            <div className="alert alert-warning">У названия несколько действующих привязок. Автоправила по распознанному продавцу пропустят такие операции.</div>
                        )}
                        <PreviewImpact
                            preview={props.preview.preview}
                            periodLabel="с этим названием в выборке"
                            comparisonLabel="Сравнение расчёта до и после изменения привязки. В выборке до 50 совпадений среди последних 2 000 операций за шесть месяцев."
                        />
                    </div>
                )}

                <LoadState
                    resource={props.resource}
                    resetHref={ROUTES.aliases()}
                    skeleton={<div className="card"><TableSkeleton label="Загружаю привязки" columns={canWrite ? [...COLUMNS, 'Действия'] : COLUMNS} rows={5} /></div>}
                >
                    {(list) => (list.items.length === 0 ? (
                        <p className="text-secondary">Привязок пока нет.</p>
                    ) : (
                        <div className="card mb-3">
                            <div className="table-responsive">
                                <table className="table table-vcenter card-table">
                                    <thead>
                                        <tr>{COLUMNS.map((column) => <th key={column}>{column}</th>)}{canWrite && <th>Действия</th>}</tr>
                                    </thead>
                                    <tbody>
                                        {list.items.map((row) => (
                                            <tr key={aliasKey(row)}>
                                                <td className="text-break">{row.merchant}</td>
                                                <td className="text-break">{row.counterparty_label}</td>
                                                <td>{row.ambiguous ? <span className="text-warning">{row.recognition}</span> : row.recognition}</td>
                                                {canWrite && (
                                                    <td>
                                                        <div className="btn-list" data-merchant-unlink>
                                                            <button type="button" className="btn btn-sm btn-outline-secondary" disabled={busy !== null} onClick={() => props.onUnlinkPreview(row)}>
                                                                {busy?.kind === 'unlink-preview' && busy.key === aliasKey(row) ? 'Проверяю…' : 'Проверить снятие'}
                                                            </button>
                                                            <button type="button" className="btn btn-sm btn-outline-danger" disabled={busy !== null} onClick={() => props.onUnlink(row)}>
                                                                {busy?.kind === 'unlink' && busy.key === aliasKey(row) ? 'Снимаю…' : 'Снять привязку'}
                                                            </button>
                                                        </div>
                                                    </td>
                                                )}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <div className="card-footer">
                                <Pagination page={list.page} perPage={list.limit} total={list.total} hrefFor={props.pageHref} onPage={props.onPage} />
                            </div>
                        </div>
                    ))}
                </LoadState>
            </div>
        </>
    );
}
