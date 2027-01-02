import { ReferencePill } from '@/react/shared/reference-picker';
import { ReferencePanel } from '@/react/shared/reference-picker/ReferencePanel';
import type { PanelProps } from '@/react/shared/reference-picker/ReferencePanel';
import { useResource } from '@/react/shared/lib/useResource';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { navClick } from '@/react/shared/lib/navClick';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { buildPeriodPresets } from '@/react/shared/period/periodPresets';
import { ProductPills } from '../../shared/ProductPills';
import type { ReportPageProps, SkuOption } from './report.types';
import { STEPS, VIEWS } from './state';
import type { Period, ReportState } from './state';

export interface ReportFilterBarProps {
    page: ReportPageProps;
    state: ReportState;
    period: Period;
    skusUrl: string;
    onChange: (patch: Partial<ReportState>) => void;
    hrefWith: (patch: Partial<ReportState>) => string;
}

/** Строка фильтров, как у «Операций ДДС»: применяются сразу, без перезагрузки страницы. */
export function ReportFilterBar({ page, state, period, skusUrl, onChange, hrefWith }: ReportFilterBarProps): JSX.Element {
    // План — на месяц целиком, а общий «Этот месяц» — по сегодня.
    const presets = [{ label: 'Месяц целиком', from: page.defaultFrom, to: page.defaultTo }, ...buildPeriodPresets()];

    return (
        <div className="vf-ops-filterbar d-print-none">
            <div className="vf-ops-filterbar__row">
                <SearchBox key={state.q} value={state.q} placeholder="SKU, артикул, название" ariaLabel="Поиск по SKU, артикулу и названию" onSubmit={(q) => onChange({ q })} />
                <PeriodFilter from={period.from} to={period.to} presets={presets} maxDays={page.maxDays} onChange={(from, to) => onChange({ from, to })} />
                <Segment label="Вид отчёта" items={VIEWS} current={state.view} hrefFor={(view) => hrefWith({ view })} onSelect={(view) => onChange({ view })} />
                {state.view === 'dynamics' && (
                    <Segment label="Шаг динамики" items={STEPS} current={state.step} hrefFor={(step) => hrefWith({ step })} onSelect={(step) => onChange({ step })} />
                )}
                <ProductPills
                    channel={state.channel}
                    selectedTags={state.tags}
                    channelLabels={page.channelLabels}
                    tags={page.tags}
                    onChannel={(channel) => onChange({ channel })}
                    onTags={(tags) => onChange({ tags })}
                />
                <ReferencePill
                    label={state.skus.length ? `SKU: ${state.skus.length}` : 'SKU'}
                    dialogLabel="Фильтр по SKU"
                    items={[]}
                    selectedIds={state.skus}
                    maxSelected={page.maxSkus}
                    onApply={(skus) => onChange({ skus })}
                    renderPanel={(props) => <SkuOptions {...props} key={skusUrl} url={skusUrl} labels={page.channelLabels} />}
                />
            </div>
        </div>
    );
}

// Загружаем варианты только на время открытия окна отчёта.
function SkuOptions({ url, labels, ...panel }: PanelProps & { url: string; labels: ReportPageProps['channelLabels'] }): JSX.Element {
    const { data, error, reload } = useResource<{ items: SkuOption[] }>(url);
    return (
        <ReferencePanel
            {...panel}
            search={{ placeholder: 'SKU, артикул, название', ariaLabel: 'Найти SKU', emptyText: 'SKU не найдены' }}
            status={error ? (
                <div role="alert">{error} <button type="button" className="btn btn-link" onClick={reload}>Повторить</button></div>
            ) : data === null ? <div role="status">Загрузка…</div> : null}
            items={(data?.items ?? []).map((item) => ({
                id: item.value,
                name: [labels[item.channel] ?? item.channel, item.sku, item.supplier_sku].filter(Boolean).join(' · '),
                hint: item.name,
            }))}
        />
    );
}

interface SegmentProps<T extends string> {
    label: string;
    items: readonly { id: T; label: string }[];
    current: T;
    hrefFor: (id: T) => string;
    onSelect: (id: T) => void;
}

function Segment<T extends string>({ label, items, current, hrefFor, onSelect }: SegmentProps<T>): JSX.Element {
    return (
        <div className="vf-ops-seg" role="group" aria-label={label}>
            {items.map(({ id, label: text }) => (
                <a key={id} href={hrefFor(id)} className={id === current ? 'active' : undefined} aria-current={id === current ? 'true' : undefined} onClick={navClick(() => onSelect(id))}>{text}</a>
            ))}
        </div>
    );
}
