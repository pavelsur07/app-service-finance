import type { FormEvent, MouseEvent } from 'react';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { dateTimeRu } from '../operations-pages/format';
import { ROUTES } from '../transactions-list/transactions.api';
import { CreateDocumentButton } from './CreateDocumentButton';
import { money } from './money';
import { LINKS } from './operation.api';
import type { Card, FormOptions, OperationApi } from './operation.api';
import { OperationDocuments } from './OperationDocuments';
import { OperationFields } from './OperationFields';
import { summaryLines } from './operationForm';
import type { OperationState, SaveFailure } from './operationForm';
import { RefundsSection } from './RefundsSection';

export interface OperationEditorViewProps {
    card: Card | null;
    options: FormOptions;
    state: OperationState;
    failure: SaveFailure;
    /** Уже записанная операция с тем же ключом. */
    recordedHref: string | null;
    notice: Notice | null;
    onNoticeClose: () => void;
    dirty: boolean;
    saving: boolean;
    editable: boolean;
    counterpartyLabel: string | undefined;
    listHref: string;
    api: OperationApi;
    onField: (patch: Partial<OperationState>) => void;
    onCounterparty: (item: PickerItem | null) => void;
    onSubmit: (event: FormEvent) => void;
    onCancel: (event: MouseEvent) => void;
    onDelete: () => void;
    onRestore: () => void;
    creatingDocument: boolean;
    onCreateDocument: () => void;
}

export function OperationEditorView(props: OperationEditorViewProps): JSX.Element {
    const { card, dirty, editable } = props;
    const errors = summaryLines(props.failure);

    return (
        <div className="dds-op" data-dirty={dirty ? '' : undefined}>
            <div className="dds-op__head">
                <div className="dds-op__heading">
                    <h1 className="dds-op__title">{card === null ? 'Новая операция ДДС' : `Операция ДДС от ${formatDateRu(card.occurred_at)}`}</h1>
                    {card !== null && <Badges card={card} />}
                    {card !== null && dirty && <span className="dds-badge dds-badge--dirty">Есть несохранённые изменения</span>}
                </div>
                {card?.actions.delete === true && (
                    <DropdownMenu label={<>Ещё <i className="ti ti-chevron-down" aria-hidden="true" /></>} buttonClassName="btn dds-op__btn">
                        {(close) => <button type="button" role="menuitem" className="dropdown-item text-danger" onClick={() => { close(); props.onDelete(); }}>Удалить операцию</button>}
                    </DropdownMenu>
                )}
            </div>

            <NoticeBar notice={props.notice} onClose={props.onNoticeClose} />
            {card !== null && <Banner card={card} onRestore={props.onRestore} />}
            {errors.length > 0 && (
                <div className="dds-op__summary" role="alert" tabIndex={-1}>
                    <strong>{props.failure.message === null ? `Не удалось сохранить: ${errors.length}. Исправьте отмеченные поля.` : 'Не удалось сохранить.'}</strong>
                    <ul>{errors.map((text) => <li key={text}>{text}</li>)}</ul>
                    {props.recordedHref !== null && <a href={props.recordedHref} className="alert-link">Открыть записанную операцию</a>}
                </div>
            )}

            <div className="dds-op__grid">
                <div className="dds-op__main">
                    <form id="dds-op-form" className="dds-op__form" noValidate onSubmit={props.onSubmit}>
                        <OperationFields
                            card={card}
                            options={props.options}
                            state={props.state}
                            errors={props.failure.fields}
                            disabled={!editable || props.saving}
                            counterpartyLabel={props.counterpartyLabel}
                            onField={props.onField}
                            onCounterparty={props.onCounterparty}
                        />
                    </form>
                    {card !== null && (
                        <>
                            <OperationDocuments
                                card={card}
                                documentHref={LINKS.documentEdit}
                                action={<CreateDocumentButton action={card.actions.create_document} busy={props.creatingDocument} dirty={dirty} onClick={props.onCreateDocument} />}
                            />
                            <RefundsSection card={card} api={props.api} locked={dirty} />
                        </>
                    )}
                </div>
                <aside className="dds-op__aside">
                    <section className="dds-card" aria-labelledby="dds-op-info-title">
                        <h2 className="dds-card__title" id="dds-op-info-title">Сведения</h2>
                        <dl className="dds-info">
                            <div><dt>Источник</dt><dd>{card?.source.label ?? 'Вручную'}</dd></div>
                            {card !== null && <div><dt>Создана</dt><dd>{dateTimeRu(card.created_at)}</dd></div>}
                            {card !== null && <div><dt>Изменена</dt><dd>{dateTimeRu(card.updated_at)}</dd></div>}
                            {card !== null && card.deleted_at !== null && <div><dt>Удалена</dt><dd>{dateTimeRu(card.deleted_at)}</dd></div>}
                        </dl>
                        <p className="dds-info__note">Статья ДДС определяет, в какой раздел отчёта о движении денег попадёт операция. Без статьи операция остаётся в «Не распределено».</p>
                    </section>
                </aside>
            </div>

            <div className="dds-op__bar">
                <span className="dds-op__status" role="status">{statusText(card, dirty, editable)}</span>
                <div className="dds-op__actions">
                    <a href={props.listHref} className="btn dds-op__btn" onClick={props.onCancel}>{editable ? 'Отмена' : 'К списку'}</a>
                    {editable && (
                        <button type="submit" form="dds-op-form" className="btn btn-primary dds-op__save" disabled={props.saving || (card !== null && !dirty)}>
                            {props.saving ? 'Сохраняю…' : 'Сохранить'}
                        </button>
                    )}
                </div>
            </div>
        </div>
    );
}

function statusText(card: Card | null, dirty: boolean, editable: boolean): string {
    if (card !== null && card.deleted_at !== null) {
        return 'Операция удалена';
    }
    if (!editable) {
        return 'Только просмотр';
    }
    if (card === null) {
        return 'Операция ещё не сохранена';
    }

    return dirty ? 'Есть несохранённые изменения' : 'Все изменения сохранены';
}

/** Направление с суммой, «Из выписки», «Удалена». */
export function Badges({ card }: { card: Card }): JSX.Element {
    const inflow = card.direction === 'INFLOW';

    return (
        <>
            <span className={`dds-badge dds-badge--${inflow ? 'in' : 'out'}`}>{inflow ? 'Приток +' : 'Отток −'}{money(card.amount, card.currency)}</span>
            {card.source.from_bank && <span className="dds-badge dds-badge--bank">Из выписки</span>}
            {card.deleted_at !== null && <span className="dds-badge dds-badge--deleted">Удалена</span>}
        </>
    );
}

function Banner({ card, onRestore }: { card: Card; onRestore: () => void }): JSX.Element {
    return (
        <>
            {card.deleted_at !== null ? (
                <div className="dds-op__banner dds-op__banner--warn" role="status">
                    <div><strong>Операция удалена и не учитывается в остатках.</strong> Поля доступны только для чтения.</div>
                    {card.actions.restore && <button type="button" className="btn dds-op__btn" onClick={onRestore}>Восстановить</button>}
                </div>
            ) : card.source.from_bank && (
                <div className="dds-op__banner dds-op__banner--info" role="note">
                    <strong>Операция загружена из банковской выписки.</strong>{' '}
                    Дата, счёт, направление и сумма пришли из банка — при их изменении остаток перестанет совпадать с выпиской.
                </div>
            )}
            {card.splits.length > 1 && (
                <div className="alert alert-info d-block" role="status">
                    Общую сумму, валюту и статью операции с несколькими строками разбивки нельзя изменить здесь. Остальные поля доступны для изменения.{' '}
                    <a href={ROUTES.splits(card.id)} className="alert-link">Изменить строки и статьи разбивки</a>
                </div>
            )}
        </>
    );
}
