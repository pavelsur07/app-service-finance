import { useState } from 'react';
import { ApiError } from '@/api/client';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { creationKey } from '@/react/shared/lib/creationKey';
import { searchCounterparties } from '@/react/shared/lib/searchCounterparties';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { adjustmentAmount, adjustmentErrors, pricingFields, fromDecimal, toDecimal } from './card';
import type { Direction } from './card';
import { NEW_CHARGE_TYPE } from './dealCard.api';
import type { Body, DealApi } from './dealCard.api';
import type { DealCard, DealCardPageProps, DealItem, Dialog } from './dealCard.types';
import { InputField, SelectField } from './fields';
import { FormDialog } from './FormDialog';

export interface DealDialogsProps {
    dialog: Dialog;
    card: DealCard;
    page: DealCardPageProps;
    api: DealApi;
    /** Выполняет запрос и показывает новую карточку. */
    run: (request: Promise<DealCard>, done: string) => Promise<void>;
    onClose: () => void;
}

export function DealDialogs({ dialog, card, page, api, run, onClose }: DealDialogsProps): JSX.Element {
    switch (dialog.kind) {
        case 'header':
            return <HeaderDialog card={card} page={page} onClose={onClose} onSave={(body) => run(api.saveHeader(body), 'Сделка изменена.')} />;
        case 'item': {
            const { item } = dialog;

            return (
                <ItemDialog
                    item={item}
                    page={page}
                    onClose={onClose}
                    onSave={(body) => (item === null ? run(api.addItem(body), 'Позиция добавлена.') : run(api.saveItem(item.id, body), 'Позиция изменена.'))}
                />
            );
        }
        case 'charge':
            return <ChargeDialog page={page} date={card.recognized_at} onClose={onClose} onSave={(body) => run(api.addCharge(body), 'Расход добавлен.')} />;
        case 'adjustment':
            return <AdjustmentDialog page={page} date={card.recognized_at} onClose={onClose} onSave={(body) => run(api.addAdjustment(body), 'Корректировка добавлена.')} />;
        case 'confirm':
            return (
                <Question
                    title="Подтвердить сделку"
                    text={`Подтвердить сделку ${card.number}? Изменить её, позиции и расходы будет нельзя, останутся только корректировки.`}
                    submitLabel="Подтвердить"
                    busyLabel="Подтверждаю…"
                    submitClass="btn-primary"
                    onClose={onClose}
                    onSubmit={() => run(api.confirm(), 'Сделка подтверждена.')}
                />
            );
        case 'cancel':
            return (
                <Question
                    title="Отменить сделку"
                    text={`Отменить сделку ${card.number}? Вернуть её в работу будет нельзя.`}
                    submitLabel="Отменить сделку"
                    busyLabel="Отменяю…"
                    onClose={onClose}
                    onSubmit={() => run(api.cancel(), 'Сделка отменена.')}
                />
            );
        case 'remove-item':
            return (
                <Question
                    title="Удалить позицию"
                    text={`Удалить позицию «${dialog.item.name}»?`}
                    submitLabel="Удалить"
                    busyLabel="Удаляю…"
                    onClose={onClose}
                    onSubmit={() => run(api.removeItem(dialog.item.id), 'Позиция удалена.')}
                />
            );
        case 'remove-charge':
            return (
                <Question
                    title="Удалить расход"
                    text={`Удалить расход «${dialog.charge.charge_type}»?`}
                    submitLabel="Удалить"
                    busyLabel="Удаляю…"
                    onClose={onClose}
                    onSubmit={() => run(api.removeCharge(dialog.charge.id), 'Расход удалён.')}
                />
            );
    }
}

interface QuestionProps {
    title: string;
    text: string;
    submitLabel: string;
    busyLabel: string;
    submitClass?: string;
    onSubmit: () => Promise<void>;
    onClose: () => void;
}

function Question({ text, submitClass = 'btn-danger', ...dialog }: QuestionProps): JSX.Element {
    return <FormDialog {...dialog} submitClass={submitClass}>{() => <p className="mb-0 text-break">{text}</p>}</FormDialog>;
}

interface FormProps {
    page: DealCardPageProps;
    onSave: (body: Body) => Promise<void>;
    onClose: () => void;
}

const SAVE = { submitLabel: 'Сохранить', busyLabel: 'Сохраняю…' };
const ADD = { submitLabel: 'Добавить', busyLabel: 'Добавляю…' };

function HeaderDialog({ card, page, onSave, onClose }: FormProps & { card: DealCard }): JSX.Element {
    const [title, setTitle] = useState(card.title ?? '');
    const [recognizedAt, setRecognizedAt] = useState(card.recognized_at);
    const [type, setType] = useState<string>(card.type);
    const [channel, setChannel] = useState<string>(card.channel);
    const [party, setParty] = useState({ id: card.counterparty?.id ?? '', label: card.counterparty?.name ?? '' });

    return (
        <FormDialog
            title="Изменить сделку"
            {...SAVE}
            fields={['title', 'recognizedAt', 'type', 'channel', 'counterpartyId']}
            onClose={onClose}
            onSubmit={() => onSave({ title, recognizedAt, type, channel, counterpartyId: party.id })}
        >
            {(errors) => (
                <>
                    <InputField label="Название" value={title} onChange={setTitle} error={errors.title} maxLength={255} autoFocus />
                    <InputField label="Дата признания" type="date" value={recognizedAt} onChange={setRecognizedAt} error={errors.recognizedAt} required />
                    <div className="row">
                        <SelectField className="col-sm-6" label="Тип сделки" options={page.types} value={type} onChange={setType} error={errors.type} required />
                        <SelectField className="col-sm-6" label="Канал" options={page.channels} value={channel} onChange={setChannel} error={errors.channel} required />
                    </div>
                    <span className="form-label">Контрагент</span>
                    <DropdownMenu
                        label={<span className="text-truncate">{party.label || 'Без контрагента'}</span>}
                        buttonClassName="btn w-100 dropdown-toggle"
                        ariaLabel={`Контрагент: ${party.label || 'не выбран'}`}
                        panelClassName="vf-ops-pop"
                    >
                        {(close) => (
                            <ListPicker
                                items={party.id ? [party] : []}
                                selectedId={party.id}
                                allLabel="Без контрагента"
                                search={{ placeholder: 'Название или ИНН', ariaLabel: 'Найти контрагента', emptyText: 'Контрагент не найден', load: searchCounterparties }}
                                onSelect={(item) => {
                                    setParty(item ?? { id: '', label: '' });
                                    close();
                                }}
                            />
                        )}
                    </DropdownMenu>
                    {errors.counterpartyId !== undefined && <div className="text-danger small mt-1" role="alert">{errors.counterpartyId}</div>}
                </>
            )}
        </FormDialog>
    );
}

function ItemDialog({ item, page, onSave, onClose }: FormProps & { item: DealItem | null }): JSX.Element {
    const [requestId] = useState(creationKey);
    const [name, setName] = useState(item?.name ?? '');
    const [kind, setKind] = useState<string>(item?.kind ?? page.itemKinds[0]?.id ?? '');
    const [unit, setUnit] = useState(item?.unit ?? '');
    const [qty, setQty] = useState(item === null ? '1' : fromDecimal(item.qty));
    const [price, setPrice] = useState(item === null ? '' : fromDecimal(item.price));
    const [mode, setMode] = useState<string>(item?.vatMode ?? '');
    const [rate, setRate] = useState(String(item?.vatRate ?? ''));
    const [cost, setCost] = useState(item?.plannedCost ? fromDecimal(item.plannedCost) : '');

    return (
        <FormDialog
            title={item === null ? 'Новая позиция' : 'Изменить позицию'}
            {...(item === null ? ADD : SAVE)}
            fields={['name', 'kind', 'unit', 'qty', 'price', 'vatMode', 'vatRate', 'plannedCost']}
            onClose={onClose}
            onSubmit={() => onSave({ ...(item === null ? { requestId } : {}), name, kind, unit, qty: toDecimal(qty), price: toDecimal(price), ...pricingFields(mode, rate, cost) })}
        >
            {(errors) => (
                <>
                    <InputField label="Наименование" value={name} onChange={setName} error={errors.name} maxLength={255} required autoFocus />
                    <div className="row">
                        <SelectField className="col-sm-6" label="Вид" options={page.itemKinds} value={kind} onChange={setKind} error={errors.kind} required />
                        <InputField className="col-sm-6" label="Единица измерения" value={unit} onChange={setUnit} error={errors.unit} maxLength={32} />
                        <InputField className="col-sm-6" label="Количество" value={qty} onChange={setQty} error={errors.qty} decimal required />
                        <InputField className="col-sm-6" label="Цена, ₽" value={price} onChange={setPrice} error={errors.price} decimal required />
                        <SelectField className="col-sm-6" label="НДС в цене" value={mode} onChange={setMode} error={errors.vatMode}
                            placeholder={item?.vatMode ? undefined : 'Не указан'}
                            options={[{ id: 'exempt', label: 'Без НДС' }, { id: 'included', label: 'Включён в цену' }, { id: 'extra', label: 'Начисляется сверху' }]} />
                        {(mode === 'extra' || mode === 'included') && (
                            <SelectField className="col-sm-6" label="Ставка НДС" value={rate} onChange={setRate} error={errors.vatRate} required
                                placeholder="Выберите ставку" options={['22', '10', '7', '5', '0', '20', '18'].map((id) => ({ id, label: id + '%' }))} />
                        )}
                        <InputField label="Плановые затраты на всю позицию, ₽" value={cost} onChange={setCost} decimal error={errors.plannedCost} required={item?.plannedCost != null} />
                    </div>
                </>
            )}
        </FormDialog>
    );
}

function ChargeDialog({ page, date, onSave, onClose }: FormProps & { date: string }): JSX.Element {
    const [requestId] = useState(creationKey);
    const [chargeTypeId, setChargeTypeId] = useState('');
    const money = useMoney(date);
    const [inputVat, setInputVat] = useState('');
    const [deductibleVat, setDeductibleVat] = useState('');

    return (
        <FormDialog
            title="Новый прямой расход"
            {...ADD}
            fields={['chargeTypeId', 'inputVat', 'deductibleVat', ...MONEY_FIELDS]}
            onClose={onClose}
            onSubmit={() => onSave({ requestId, chargeTypeId, ...money.body(), inputVat: toDecimal(inputVat) || null, deductibleVat: toDecimal(deductibleVat) || null })}
        >
            {(errors) => (
                <>
                    <SelectField label="Тип расходов" options={page.chargeTypes} placeholder="Выберите тип" value={chargeTypeId} onChange={setChargeTypeId} error={errors.chargeTypeId} required autoFocus />
                    {page.chargeTypes.length === 0 && <p className="text-secondary">Включённых типов расходов нет. <a href={NEW_CHARGE_TYPE}>Создать тип</a></p>}
                    {money.fields(errors)}
                    <InputField label="Входной НДС в сумме, ₽" value={inputVat} onChange={setInputVat} decimal error={errors.inputVat} />
                    {page.canFinanceWrite && <InputField label="Подтверждённый вычет, ₽" value={deductibleVat} onChange={setDeductibleVat} decimal error={errors.deductibleVat} />}
                    <p className="text-secondary">Без подтверждения в расход входит вся сумма. Укажите 0, если вычета нет.</p>
                </>
            )}
        </FormDialog>
    );
}

function AdjustmentDialog({ page, date, onSave, onClose }: FormProps & { date: string }): JSX.Element {
    const [requestId] = useState(creationKey);
    const [type, setType] = useState('');
    const [direction, setDirection] = useState<Direction>('');
    const money = useMoney(date);
    const save = (): Promise<void> => {
        const errors = adjustmentErrors(type, direction, money.amount);
        if (Object.keys(errors).length > 0) {
            return Promise.reject(new ApiError(422, 'validation_failed', '', errors));
        }

        return onSave({ requestId, type, ...money.body(), amount: adjustmentAmount(type, direction, money.amount) });
    };

    return (
        <FormDialog
            title="Новая корректировка"
            {...ADD}
            fields={['type', 'direction', ...MONEY_FIELDS]}
            onClose={onClose}
            onSubmit={save}
        >
            {(errors) => (
                <>
                    <SelectField label="Тип корректировки" options={page.adjustmentTypes} placeholder="Выберите тип" value={type} onChange={setType} error={errors.type} required autoFocus />
                    <p className="text-secondary small">Возврат и скидка уменьшают сумму сделки. Удалить корректировку нельзя, ошибку можно поправить исправлением.</p>
                    {type === 'correction' && <SelectField label="Как изменить сумму сделки" options={DIRECTIONS} placeholder="Выберите" value={direction} onChange={(value) => setDirection(value as Direction)} error={errors.direction} required />}
                    {money.fields(errors)}
                </>
            )}
        </FormDialog>
    );
}

const DIRECTIONS = [{ id: 'increase', label: 'Увеличить' }, { id: 'decrease', label: 'Уменьшить' }];
const MONEY_FIELDS = ['recognizedAt', 'amount', 'comment'];

/** Дата, сумма и комментарий — общие для расхода и корректировки. */
function useMoney(date: string): { amount: string; body: () => Body; fields: (errors: Readonly<Record<string, string>>) => JSX.Element } {
    const [recognizedAt, setRecognizedAt] = useState(date);
    const [amount, setAmount] = useState('');
    const [comment, setComment] = useState('');

    return {
        amount,
        body: () => ({ recognizedAt, amount: toDecimal(amount), comment }),
        fields: (errors) => (
            <>
                <div className="row">
                    <InputField className="col-sm-6" label="Дата признания" type="date" value={recognizedAt} onChange={setRecognizedAt} error={errors.recognizedAt} required />
                    <InputField className="col-sm-6" label="Сумма, ₽" value={amount} onChange={setAmount} error={errors.amount} decimal required />
                </div>
                <InputField label="Комментарий" value={comment} onChange={setComment} error={errors.comment} maxLength={255} />
            </>
        ),
    };
}
