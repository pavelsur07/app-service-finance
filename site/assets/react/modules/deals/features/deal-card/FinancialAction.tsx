import { ReferenceField, ReferenceCell } from '@/react/shared/reference-picker';
import type { ReferenceItem } from '@/react/shared/reference-picker/model';
import { createContext, useContext, useId, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { ApiError } from '@/api/client';
import { creationKey } from '@/react/shared/lib/creationKey';
import { Amount } from '@/react/shared/ui/Amount';
import type { Body } from './dealCard.api';
import { financialBody } from './financial';
import type { Breakdown } from './financial';
import type { FinancialPanelProps as Props } from './FinancialPanel';

interface MoneyProps {
    value?: string | null;
}

export function Money({ value }: MoneyProps): JSX.Element {
    return value == null ? <>—</> : <Amount value={value} currency="₽" />;
}

interface MetricsProps {
    entries: [string, string | null][];
}

export function Metrics({ entries }: MetricsProps): JSX.Element {
    return <dl className="row g-3 mb-3">{entries.map(([label, amount]) => (
        <div className="col-6 col-md-4 col-xl-3 text-break" key={label}>
            <dt className="text-secondary fw-normal">{label}</dt>
            <dd className="fs-3 mb-0"><Money value={amount} /></dd>
        </div>
    ))}</dl>;
}

interface FieldProps {
    name: string;
    label: string;
    value?: string | null;
    options?: ReferenceItem[];
    dictionary?: string;
    optional?: boolean;
    date?: boolean;
}

export const ProjectError = createContext<string | undefined>(undefined);
export const InvalidatePreview = createContext<() => void>(() => undefined);

export function ActionReference({name,label,options = [],optional,value,dictionary,disabled,cell}:FieldProps & {disabled?:boolean; cell?:boolean}): JSX.Element {
    const invalidate = useContext(InvalidatePreview);
    const [id,select] = useState(value ?? '');
    const uid = useId();
    const Picker = cell ? ReferenceCell : ReferenceField;
    const empty = cell ? 'Общий расход' : optional ? 'Не выбрано' : 'Выберите';
    const picker = <Picker items={options} value={id} dictionary={dictionary} disabled={disabled}
        name={disabled ? undefined : name} tree={dictionary === 'pl'}
        buttonProps={{id:uid,'aria-label':label, 'aria-required': !optional}}
        placeholder={empty} allLabel={empty}
        onChange={next => {select(next);invalidate();}} />;
    return cell ? picker : <div className="vf-reference-column">
        <label className="form-label" htmlFor={uid}>{label}</label>{picker}
    </div>;
}

export function Field({ name, label, value, options, optional, date, dictionary }: FieldProps): JSX.Element {
    if (dictionary) return <ActionReference {...{name, label, value, options, optional, dictionary}} />;
    return <label className="col-12 col-md-6 col-lg-4">
        <span className="form-label">{label}</span>
        {options ? <select className="form-select" name={name} defaultValue={value ?? ''} required={!optional}>
            <option value="">{optional ? 'Не выбрано' : 'Выберите'}</option>
            {options.map(o => <option value={o.id} key={o.id}>{o.name}</option>)}
        </select> : <input className="form-control" type={date ? 'date' : 'text'} name={name} defaultValue={value ?? ''} required={!optional} />}
    </label>;
}

interface ActionProps {
    serialize?: (values: FormData) => Body;
    disabled?: boolean;
    preview?: Props['preview'];
    path: string;
    label: string;
    children: ReactNode;
    extra?: Body;
    save: Props['save'];
}

export function Action({ path, label, children, extra, save, preview, disabled, serialize = financialBody }: ActionProps): JSX.Element {
    const [key] = useState(creationKey);
    const [error, setError] = useState('');
    const [projectError, setProjectError] = useState<string>();
    const [busy, setBusy] = useState(false);
    const [calculation, setCalculation] = useState<Breakdown | null>(null);
    const sending = useRef(false);
    const submit = async (e: FormEvent<HTMLFormElement>): Promise<void> => {
        e.preventDefault();
        if (sending.current || disabled) return;
        const missing = e.currentTarget.querySelector<HTMLButtonElement>('button[aria-required="true"][value=""]:enabled');
        if (missing) {
            missing.focus();
            setError('Заполните поле «' + missing.getAttribute('aria-label') + '».');
            return;
        }
        const hasProjectField = e.currentTarget.querySelector('button#projectId') !== null;
        const values = new FormData(e.currentTarget);
        const body = serialize(values);
        if (path === '/amendments' && !body.changes && !body.remainingAmounts) {
            setError('Измените условия или стоимость остатка по позиции.');
            return;
        }
        if (path === '/corrections' && !body.lineAmounts) {
            setError('Укажите изменение стоимости хотя бы одной позиции.');
            return;
        }
        if (path === '/payments' && !body.saleAmounts && !body.advances) {
            setError('Выберите назначения платежа.');
            return;
        }
        if (path !== '/terms' && path !== '/charges/deduction' && path !== '/costs/unlink') body.requestId = key;
        sending.current = true;
        setBusy(true);
        setError('');
        setProjectError(undefined);
        try {
            if (preview && !calculation) {
                if (!body.quantities && !body.lineAmounts) {
                    setError('Укажите количество или сумму хотя бы одной позиции.');
                    return;
                }
                const result = await preview({ ...body, ...extra });
                const [whole, fraction = ''] = String(body.gross).split('.');
                if (BigInt(result.gross.replace('.', '')) !== BigInt(whole + fraction.padEnd(2, '0'))) {
                    setError('По позициям получилось ' + result.gross + ' ₽. Сверьте сумму с документом.');
                    return;
                }
                setCalculation(result);
                return;
            }
            if (calculation) {
                body.confirmedCost = calculation.manual;
                body.previewVersion = calculation.version;
            }
            await save(path, { ...body, ...extra });
        } catch (reason) {
            if (reason instanceof ApiError && reason.status === 422) setCalculation(null);
            if (reason instanceof ApiError && reason.fields?.projectId && (path === '/terms' || path === '/amendments' || hasProjectField)) {
                setProjectError(reason.fields.projectId);
                return;
            }
            if (reason instanceof ApiError && reason.fields?.projectId && path === '/sales') {
                setError(reason.fields.projectId + '. Обновите карточку и выберите проект акта.');
                return;
            }
            setError(reason instanceof ApiError && reason.status !== 0
                ? Object.values(reason.fields ?? {}).join(' ') || reason.message
                : 'Нет ответа. Повторите отправку в этой форме или обновите карточку для проверки.');
        } finally {
            sending.current = false;
            setBusy(false);
        }
    };
    return <form onSubmit={submit} onChange={() => setCalculation(null)} className="mt-3">
        <fieldset disabled={busy} className="row g-3 align-items-end">
            <InvalidatePreview.Provider value={() => {setCalculation(null);setProjectError(undefined);}}>
                <ProjectError.Provider value={projectError}>{children}</ProjectError.Provider>
            </InvalidatePreview.Provider>
            {calculation && <div className="col-12 bg-light rounded p-3" role="status">
                <h3>Проверьте суммы акта</h3>
                <Metrics entries={[['С НДС', calculation.gross], ['Выручка без НДС', calculation.net], ['Себестоимость', calculation.cost], ['Новые расходы ОПиУ', calculation.manual]]} />
                <div>Проведение подтверждает указанные суммы. Измените поля для повторного расчёта.</div>
            </div>}
            <div className="col-12"><button className="btn btn-primary" type="submit" disabled={disabled}>{busy ? 'Обработка…' : preview && !calculation ? 'Рассчитать акт' : label}</button></div>
        </fieldset>
        {error && <div role="alert" className="alert alert-danger mt-2">{error}</div>}
    </form>;
}

export function Currency(): JSX.Element {
    return <label className="col-12"><input type="checkbox" className="form-check-input me-2" name="currency" value="RUB" required />Подтверждаю расчёты в рублях</label>;
}
