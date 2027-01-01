import { FieldError } from '@/react/shared/ui/FieldError';
import { creationKey } from '@/react/shared/lib/creationKey';
import { Amount } from '@/react/shared/ui/Amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { pluralRu } from '@/react/shared/format/plural';
import { kinds } from '../common/kinds';
import type { Fields } from '../common/useSave';
import { changeType, emptyCharge, type Charge, type totals } from './form';
import type { DealFormProps } from './DealFormWidget';
interface Props {
    props: DealFormProps;
    rows: Charge[];
    locked: boolean;
    busy: boolean;
    fields: Fields;
    sum: ReturnType<typeof totals>;
    set: (rows: Charge[]) => void;
}
export function Charges({ props, rows, locked, busy, fields, sum, set }: Props) {
    const { chargeTypes, costSettings, canFinanceWrite, today } = props;
    const cats = costSettings?.categories.filter((c) => c.flow === 'EXPENSE') ?? [];
    const category = (id?: string) =>
        id ? (cats.find((c) => c.id === id)?.name ?? 'Статья удалена') : 'Выбирать при проведении';
    const add = !locked && (
        <button
            type="button"
            className="btn btn-sm ms-auto"
            onClick={() => set([...rows, emptyCharge(creationKey(), today)])}
        >
            <i className="ti ti-plus me-1" />
            Добавить расход
        </button>
    );
    return (
        <fieldset disabled={busy} className="card vf-docform-section vf-dc">
            <div className="card-header">
                <div>
                    <h2 className="card-title">Прямые расходы</h2>
                    <div className="vf-dc-sub">
                        {rows.length} {pluralRu(rows.length, ['расход', 'расхода', 'расходов'])} · уменьшают маржу сделки
                    </div>
                </div>
                {rows.length > 0 && add}
                {locked && (
                    <span className="ms-auto text-muted">
                        <i className="ti ti-lock" /> только чтение
                    </span>
                )}
            </div>
            {!rows.length ? (
                <div className="vf-dc-empty">
                    <i className="ti ti-receipt-2" />
                    <div>
                        <b>Расходов пока нет.</b> Добавьте затраты на товары, материалы или услуги.
                    </div>
                    {add}
                </div>
            ) : (
                <div className="table-responsive">
                    <table className="table card-table vf-dc-table">
                        <thead>
                            <tr>
                                <th>№</th>
                                <th>Тип расхода{!locked && ' *'}</th>
                                <th>Комментарий</th>
                                <th>Дата</th>
                                <th className="text-end">Сумма, ₽{!locked && ' *'}</th>
                                <th className="text-end">Входной НДС, ₽</th>
                                {costSettings && <th>Статья ОПиУ</th>}
                                {!locked && <th />}
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row, i) => {
                                const change = (patch: Partial<Charge>) =>
                                    set(rows.map((c) => (c.id === row.id ? { ...row, ...patch } : c)));
                                const key = 'charges[' + row.id + '].';
                                const error = (field: string) =>
                                    fields[key + field] && (
                                        <FieldError>{fields[key + field]}</FieldError>
                                    );
                                const type = chargeTypes.find((t) => t.id === row.chargeTypeId);
                                const fromType = costSettings?.expenseMappings[row.chargeTypeId];
                                const selected = row.expenseCategoryId || fromType || '';
                                const input = (name: 'amount' | 'inputVat' | 'recognizedAt' | 'comment', label: string) => {
                                    const money = name === 'amount' || name === 'inputVat';
                                    const date = name === 'recognizedAt';
                                    if (locked)
                                        return date ? (
                                            formatDateRu(row[name])
                                        ) : money && row[name] ? (
                                            <Amount value={row[name]} />
                                        ) : (
                                            row[name] || '—'
                                        );
                                    return (
                                        <>
                                            <input
                                                className={
                                                    'form-control form-control-sm' +
                                                    (money ? ' vf-dc-num' : '') +
                                                    (fields[key + name] ? ' is-invalid' : '')
                                                }
                                                type={date ? 'date' : 'text'}
                                                aria-label={label + ' ' + (i + 1)}
                                                inputMode={money ? 'decimal' : undefined}
                                                value={row[name]}
                                                maxLength={money ? 18 : 255}
                                                placeholder={name === 'inputVat' ? 'без НДС' : ''}
                                                onChange={(e) => change({ [name]: e.target.value })}
                                            />
                                            {error(name)}
                                        </>
                                    );
                                };
                                return (
                                    <tr key={row.id}>
                                        <td className="vf-dc-n">{i + 1}</td>
                                        <td className="vf-dc-c-type">
                                            {locked ? (
                                                <span className="vf-dc-type">
                                                    <i
                                                        className={
                                                            'ti vf-dc-kind ' + kinds.find((k) => k.id === type?.kind)?.icon
                                                        }
                                                    />
                                                    {type?.name}
                                                </span>
                                            ) : (
                                                <select
                                                    aria-label={'Тип расхода ' + (i + 1)}
                                                    className={
                                                        'form-select form-select-sm' +
                                                        (fields[key + 'chargeTypeId'] ? ' is-invalid' : '')
                                                    }
                                                    value={row.chargeTypeId}
                                                    onChange={(e) =>
                                                        change(changeType(row, e.target.value, canFinanceWrite))
                                                    }
                                                >
                                                    <option value="">Выберите тип</option>
                                                    {kinds.map((k) => {
                                                        const options = chargeTypes.filter(
                                                            (t) =>
                                                                t.kind === k.id &&
                                                                (t.is_active || t.id === row.chargeTypeId),
                                                        );
                                                        return (
                                                            options.length > 0 && (
                                                                <optgroup key={k.id} label={k.group}>
                                                                    {options.map((t) => (
                                                                        <option key={t.id} value={t.id}>
                                                                            {t.name}
                                                                            {!t.is_active && ' (отключён)'}
                                                                        </option>
                                                                    ))}
                                                                </optgroup>
                                                            )
                                                        );
                                                    })}
                                                </select>
                                            )}
                                            {error('chargeTypeId')}
                                        </td>
                                        <td className="vf-dc-c-comment">{input('comment', 'Комментарий')}</td>
                                        <td className="vf-dc-c-date">{input('recognizedAt', 'Дата')}</td>
                                        <td className="vf-dc-c-sum text-end">{input('amount', 'Сумма')}</td>
                                        <td className="vf-dc-c-vat text-end">{input('inputVat', 'Входной НДС')}</td>
                                        {costSettings && (
                                            <td className="vf-dc-c-cat">
                                                {locked || !canFinanceWrite ? (
                                                    category(selected)
                                                ) : (
                                                    <>
                                                        <select
                                                            aria-label={'Статья ОПиУ ' + (i + 1)}
                                                            className={
                                                                'form-select form-select-sm' +
                                                                (row.expenseCategoryId ? ' is-over' : '')
                                                            }
                                                            disabled={!type}
                                                            value={selected}
                                                            onChange={(e) =>
                                                                change({
                                                                    expenseCategoryId:
                                                                        e.target.value === fromType ? '' : e.target.value,
                                                                })
                                                            }
                                                        >
                                                            {!fromType && <option value="">Выбирать при проведении</option>}
                                                            {selected && !cats.some((c) => c.id === selected) && (
                                                                <option value={selected} disabled>
                                                                    Статья удалена
                                                                </option>
                                                            )}
                                                            {cats.map((c) => (
                                                                <option key={c.id} value={c.id}>
                                                                    {c.name}
                                                                </option>
                                                            ))}
                                                        </select>
                                                        {row.expenseCategoryId && (
                                                            <div className="vf-dc-over">
                                                                Изменена для этой сделки · по типу: {category(fromType)}{' '}
                                                                <button
                                                                    type="button"
                                                                    className="btn btn-link"
                                                                    onClick={() => change({ expenseCategoryId: '' })}
                                                                >
                                                                    Вернуть
                                                                </button>
                                                            </div>
                                                        )}
                                                    </>
                                                )}
                                                {error('expenseCategoryId')}
                                            </td>
                                        )}
                                        {!locked && (
                                            <td className="vf-dc-c-del">
                                                <button
                                                    type="button"
                                                    className="btn vf-ops-icon"
                                                    aria-label={'Удалить расход ' + (i + 1)}
                                                    onClick={() => set(rows.filter((r) => r.id !== row.id))}
                                                >
                                                    <i className="ti ti-trash" />
                                                </button>
                                            </td>
                                        )}
                                    </tr>
                                );
                            })}
                        </tbody>
                        <tfoot>
                            <tr>
                                <td />
                                <td colSpan={3} className="vf-dc-total-l">
                                    Итого прямых расходов
                                </td>
                                <td className="text-end vf-dc-total">
                                    <Amount value={sum.amount} />
                                </td>
                                <td className="text-end vf-dc-total">
                                    <Amount value={sum.vat} />
                                </td>
                                {costSettings && <td />}
                                {!locked && <td />}
                            </tr>
                        </tfoot>
                    </table>
                </div>
            )}
            <div className="vf-dc-hint">
                <i className="ti ti-info-circle" />
                {locked
                    ? 'Расходы подтверждённой сделки меняются корректировкой в карточке сделки.'
                    : 'Статья ОПиУ подставляется из типа расхода. Если поменять её здесь, изменится только эта сделка — справочник типов не меняется.'}
            </div>
        </fieldset>
    );
}
