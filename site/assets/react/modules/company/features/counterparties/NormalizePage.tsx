import { useState } from 'react';
import { formatDecimal } from '@/react/shared/format/amount';
import { leaveNotice } from '@/react/shared/lib/nextNotice';
import { useReloadOnReturn } from '@/react/shared/lib/useReloadOnReturn';
import { useResource } from '@/react/shared/lib/useResource';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { errorText } from '@/react/shared/ui/Notice';
import { NORMALIZE_URL, normalizeNames, ROUTES } from './counterparties.api';
import type { CounterpartiesPageProps, NormalizePreview } from './counterparties.types';
import { CounterpartyShell } from './CounterpartyShell';

const num = (value: number): string => formatDecimal(String(value), 0);

/** «Нормализация названий»: было → станет, запись — по кнопке. */
export function NormalizePage({ csrfToken }: CounterpartiesPageProps): JSX.Element {
    const preview = useResource<NormalizePreview>(NORMALIZE_URL);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    useReloadOnReturn(saving);

    const apply = (): void => {
        setSaving(true);
        setError(null);
        normalizeNames(csrfToken).then(({ changed, skippedConcurrent }) => {
            leaveNotice(`Обновлено названий: ${num(changed)}.${skippedConcurrent > 0 ? ` Пропущено ${num(skippedConcurrent)} — их изменили во время обработки.` : ''}`);
            window.location.assign(ROUTES.index);
        }, (reason: unknown) => {
            setSaving(false);
            setError(errorText(reason));
        });
    };

    return (
        <CounterpartyShell title="Нормализация названий контрагентов" current="Нормализация названий" actions={<a href={ROUTES.index} className="btn btn-outline-secondary">К контрагентам</a>}>
            <div className="card mb-4">
                <div className="card-body">
                    <p className="text-secondary">
                        Названия приводятся к виду «ООО «Ромашка»», «ИП Иванов Иван Иванович». Исходное название сохраняется, названия,
                        исправленные вручную, не меняются. Учитываются и архивные контрагенты. До кнопки «Применить» ничего не записывается.
                    </p>
                    <LoadState resource={preview} resetHref={ROUTES.normalize} notFound={{ href: ROUTES.index, label: 'К контрагентам' }} skeleton={<BlockSkeleton label="Проверяю названия" lines={6} />}>
                        {(data) => (
                            <>
                                <div className="row g-3 mb-3">
                                    <div className="col-auto"><div className="text-secondary">Изменится</div><div className="h2 mb-0">{num(data.changed)}</div></div>
                                    <div className="col-auto"><div className="text-secondary">Останется как есть</div><div className="h2 mb-0">{num(data.unchanged)}</div></div>
                                </div>
                                {data.changed === 0 && <div className="alert alert-secondary mb-3">Видимых изменений нет — названия уже приведены.</div>}
                                {data.samples.length > 0 && (
                                    <div className="table-responsive mb-3">
                                        <table className="table table-vcenter">
                                            <thead><tr><th>Было</th><th>Станет</th></tr></thead>
                                            <tbody>{data.samples.map((row, i) => <tr key={i}><td className="text-break">{row.before}</td><td className="text-break">{row.after}</td></tr>)}</tbody>
                                        </table>
                                    </div>
                                )}
                                {data.samples.length >= data.samplesLimit && <p className="text-secondary">Показаны первые {num(data.samplesLimit)}.</p>}
                                {data.becameUnrecognised > 0 && <p className="text-secondary">Ещё {num(data.becameUnrecognised)} вернутся к исходному названию: правила не уверены в разборе.</p>}
                                {error !== null && <div className="alert alert-danger" role="alert">{error}</div>}
                                {/* Без видимых изменений строки всё равно ждут записи версии правил — иначе пересчитываются при каждом открытии. */}
                                {data.processed > 0 && (
                                    <div className="btn-list">
                                        <button type="button" className="btn btn-primary" disabled={saving} onClick={apply}>{saving ? 'Применяю…' : 'Применить'}</button>
                                        <a href={ROUTES.index} className="btn btn-link">Отмена</a>
                                    </div>
                                )}
                            </>
                        )}
                    </LoadState>
                </div>
            </div>
        </CounterpartyShell>
    );
}
