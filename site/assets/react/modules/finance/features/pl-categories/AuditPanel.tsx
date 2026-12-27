import { filters, filterIssues, type Filter } from './audit';
import { ROUTES } from './plCategories.api';
import type { useAudit } from './useAudit';

interface Props {
    audit: ReturnType<typeof useAudit>;
    canWrite: boolean;
}

const states = {
    disabled: 'ИИ отключён. Доступна проверка названий по правилам.',
    insufficient: 'Недостаточно статей для сравнения.',
    pending: 'ИИ сравнивает назначение статей. Ответ может занять несколько минут.',
    failed: 'Не удалось получить ответ ИИ. Системные результаты сохранены.',
    stale: 'Изменились данные или истёк срок проверки. Запустите поиск заново.',
    budget: 'Достигнут лимит ИИ. Доступна проверка по правилам.',
    ready: 'Смысловое сравнение завершено.',
};

export function AuditPanel({ audit, canWrite }: Props): JSX.Element | null {
    const { report, selected, status, filter, hidden, ai } = audit;
    if (status === 'idle') return null;
    const issues = filterIssues([...(report?.issues ?? []), ...(ai?.issues ?? [])], filter, hidden);
    const link = (id: string): JSX.Element => canWrite
        ? <a href={ROUTES.edit(id)}>{report?.paths[id] ?? 'Статья'}</a>
        : <span>{report?.paths[id]}</span>;
    return (
        <section className="card card-body mb-3 text-break" ref={audit.panel} tabIndex={-1} aria-label="Результаты проверки">
            <div className="d-flex align-items-center gap-2 mb-2">
                <h2 className="m-0">{selected ? selected.name : 'Проверка справочника'}</h2>
                <button type="button" className="btn-close ms-auto" aria-label="Закрыть проверку" onClick={audit.close} />
            </div>
            {status === 'loading' && <p role="status">Проверяем связи и формулы…</p>}
            {status === 'error' && <div role="alert">Проверка недоступна. {audit.period && 'Проверьте период от 1 до 12 месяцев.'} <button type="button" className="btn btn-sm" onClick={() => void audit.run(selected, filter === 'duplicates', audit.period)}>Повторить</button></div>}
            {report && selected && (
                <>
                    <p>{report.paths[selected.id]} · Операций в документах — {report.operations}</p>
                    <p>{selected.formula ? 'Формула ' + selected.formula : selected.type === 'LEAF_INPUT' ? 'Значение поступает из операций ОПиУ.' : selected.type === 'SUBTOTAL' ? 'Сумма вложенных строк с учётом их весов.' : 'У показателя нет формулы.'}</p>
                    {report.inputs[selected.id]?.map((id) => <div key={id}>Включает {link(id)}</div>)}
                    {Object.entries(report.inputs).filter(([, ids]) => ids.includes(selected.id)).map(([id]) => <div key={id}>Входит в {link(id)}</div>)}
                    {report.links?.map(({ href, label }) => <a key={href} href={href}>{label}</a>)}
                    {report.warning ? <p role="alert">{report.warning}</p> : selected.type === 'LEAF_INPUT' && (
                        <div className="mt-2">
                            <strong>Контрольный расчёт</strong>
                            <p>Меняем значение статьи с 0 до 1 при нулевых остальных статьях. Показаны изменения в единицах расчёта.</p>
                            {Object.entries(report.effect ?? {}).map(([id, value]) => <div key={id}>{link(id)} · {value > 0 ? '+' : ''}{value}</div>)}
                            {report.conditional?.map((id) => <div key={id}>{link(id)} · зависит от условий и других значений</div>)}
                            {!Object.keys(report.effect ?? {}).length && !report.conditional?.length && <p>В этом примере итоги не изменились.</p>}
                        </div>
                    )}
                    {report.issues.filter((i) => i.ids.includes(selected.id)).map((i) => <p key={i.message}>{i.message}</p>)}
                </>
            )}
            {report && !selected && (
                <>
                    <div className="d-flex flex-wrap gap-2 align-items-center">
                        <select className="form-select w-auto" aria-label="Фильтр замечаний" value={filter} onChange={(e) => audit.setFilter(e.target.value as Filter)}>
                            {Object.entries(filters).filter(([key]) => key === 'all' || Boolean(report.period) === ['unused', 'zero', 'detail'].includes(key)).map(([key, text]) => <option key={key} value={key}>{text}</option>)}
                        </select>
                        {report.period && <strong>{report.period}</strong>}
                        <span>Статей проверено — {Object.keys(report.paths).length} · Скрыто — {hidden.length}</span>
                        {!report.period && !ai && <button type="button" className="btn btn-sm" onClick={() => void audit.suggest()}>Сравнить с ИИ</button>}
                    </div>
                    {ai && <div role="status" className="my-2">{states[ai.state]}{' '}
                        {ai.state === 'ready' && <>Проверено ИИ {ai.checked} из {ai.total}. Предположений — {ai.issues?.length ?? 0}.</>}
                        {ai.state === 'failed' && <button type="button" className="btn btn-sm" onClick={() => void audit.suggest()}>Повторить поиск ИИ</button>}
                    </div>}
                    {!issues.length && <p className="mt-2 mb-0">По выбранному фильтру замечаний нет.</p>}
                    {issues.map((item, index) => (
                        <div className="border-top mt-2 pt-2" key={index}>
                            <strong>{filters[item.severity]} · {filters[item.source]}</strong>
                            <div>{item.message}</div>
                            {item.url && <a href={item.url}>Посмотреть операции</a>}
                            {item.ids.map((id) => <div key={id}>{link(id)}</div>)}
                            {item.severity !== 'error' && <button type="button" className="btn btn-link p-0" onClick={() => audit.hide(item)}>Скрыть до закрытия</button>}
                        </div>
                    ))}
                </>
            )}
        </section>
    );
}
