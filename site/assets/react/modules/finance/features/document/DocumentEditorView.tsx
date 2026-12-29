import type { FormEvent, ReactNode, RefObject } from 'react';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { pluralRu } from '@/react/shared/format/plural';
import { BasisSection, Reconciliation } from './Basis';
import { kopecks } from './amounts';
import { ROUTES } from './document.api';
import type { Card } from './document.api';
import { cardCrumb, cardTitle, DocumentHead } from './DocumentHead';
import { summaryLines } from './documentForm';
import type { DocumentState, SaveFailure, Totals } from './documentForm';

export interface DocumentEditorViewProps {
    mode: 'new' | 'copy' | 'edit';
    /** Сохранённый документ; null — создание и копия. */
    card: Card | null;
    state: DocumentState;
    totals: Totals;
    failure: SaveFailure;
    summaryRef: RefObject<HTMLDivElement>;
    dirty: boolean;
    saving: boolean;
    editable: boolean;
    /** Уже созданный документ с тем же ключом. */
    savedHref: string | null;
    header: ReactNode;
    operations: ReactNode;
    onFill: () => void;
    onSubmit: (event: FormEvent) => void;
    onDelete: () => void;
    onReopen: () => void;
}

const TITLES = { new: 'Новый документ ОПиУ', copy: 'Копия документа ОПиУ' };

export function DocumentEditorView(props: DocumentEditorViewProps): JSX.Element {
    const { mode, card, state, dirty, editable, failure } = props;
    const errors = summaryLines(failure, state.rows);
    const basis = card?.basis ?? null;
    const rest = basis === null ? 0 : kopecks(basis.available) - props.totals.sum;

    return (
        <>
            <DocumentHead
                title={card === null ? TITLES[mode === 'copy' ? 'copy' : 'new'] : cardTitle(card)}
                crumb={card === null ? 'Новый документ' : cardCrumb(card)}
                card={card}
                dirty={dirty}
                actions={card === null ? undefined : <MoreMenu card={card} onDelete={props.onDelete} />}
            />
            {errors.length > 0 && (
                <div className="alert alert-danger vf-docform-summary" role="alert" tabIndex={-1} ref={props.summaryRef}>
                    <div className="vf-docform-summary__title">
                        {failure.message === null ? `Не удалось сохранить: ${errors.length} ${pluralRu(errors.length, ['ошибка', 'ошибки', 'ошибок'])}. Исправьте отмеченные поля.` : 'Не удалось сохранить.'}
                    </div>
                    <ul>
                        {errors.map(({ text, target }) => (
                            <li key={text}>
                                {target === null ? text : <a href={`#${target}`} onClick={(event) => { event.preventDefault(); focusField(target); }}>{text}</a>}
                            </li>
                        ))}
                    </ul>
                    {props.savedHref !== null && <a href={props.savedHref}>Открыть созданный документ</a>}
                    {failure.conflict === 'changed' && <button type="button" className="btn btn-sm mt-2" onClick={props.onReopen}>Открыть заново без моих правок</button>}
                </div>
            )}
            <form className="vf-docform" noValidate onSubmit={props.onSubmit}>
                <fieldset disabled={!editable || props.saving}>
                    <div className={`vf-docform-grid${card === null || basis !== null ? ' vf-docform-grid--aside' : ''}`}>
                        <div className="vf-docform-main">
                            {props.header}
                            {card !== null && basis !== null && <BasisSection card={card} basis={basis} />}
                        </div>
                        {card === null && <aside className="vf-docform-aside"><Help /></aside>}
                        {card !== null && basis !== null && (
                            <aside className="vf-docform-aside">
                                <Reconciliation basis={basis} currency={card.currency} rest={rest} dirty={dirty} onFill={editable ? props.onFill : undefined} />
                            </aside>
                        )}
                    </div>
                    {props.operations}
                </fieldset>
                <div className="vf-docform-footer d-print-none">
                    <span className="vf-docform-footer__state">{footerText(props, errors.length > 0)}</span>
                    <div className="btn-list">
                        <a className="btn" href={ROUTES.list}>{editable ? 'Отмена' : 'К списку документов'}</a>
                        {editable && <button type="submit" className="btn btn-primary" disabled={props.saving || (mode === 'edit' && !dirty)}>{mode === 'edit' ? 'Сохранить' : 'Создать документ'}</button>}
                    </div>
                </div>
            </form>
        </>
    );
}

export function focusField(id: string): void {
    const field = document.getElementById(id);
    field?.scrollIntoView({ block: 'center' });
    field?.focus({ preventScroll: true });
}

function footerText({ mode, dirty, saving, editable }: DocumentEditorViewProps, failed: boolean): string {
    if (!editable) {
        return 'Документ открыт только для чтения';
    }
    if (saving) {
        return 'Сохраняю…';
    }
    if (failed) {
        return 'Есть ошибки — исправьте и сохраните ещё раз';
    }
    if (dirty) {
        return 'Есть несохранённые изменения';
    }

    return mode === 'edit' ? 'Все изменения сохранены' : 'Документ ещё не создан. Заполните операции и нажмите «Создать документ».';
}

function MoreMenu({ card, onDelete }: { card: Card; onDelete: () => void }): JSX.Element {
    return (
        <DropdownMenu label={<>Ещё <i className="ti ti-chevron-down ms-1" aria-hidden="true" /></>} buttonClassName="btn">
            {(close) => (
                <>
                    {card.actions.copy && <a role="menuitem" className="dropdown-item" href={ROUTES.copy(card.id)} onClick={close}><i className="ti ti-copy me-2" aria-hidden="true" /> Дублировать документ</a>}
                    {card.basis !== null && <a role="menuitem" className="dropdown-item" href={ROUTES.cashOperation(card.basis.id)} onClick={close}><i className="ti ti-arrows-exchange me-2" aria-hidden="true" /> Открыть операцию ДДС</a>}
                    <a role="menuitem" className="dropdown-item" href={ROUTES.json(card.id)} target="_blank" rel="noopener" onClick={close}><i className="ti ti-download me-2" aria-hidden="true" /> Выгрузить JSON</a>
                    {card.actions.delete && (
                        <>
                            <div className="dropdown-divider" />
                            <button type="button" role="menuitem" className="dropdown-item text-danger" onClick={() => { close(); onDelete(); }}><i className="ti ti-trash me-2" aria-hidden="true" /> Удалить документ</button>
                        </>
                    )}
                </>
            )}
        </DropdownMenu>
    );
}

function Help(): JSX.Element {
    return (
        <section className="card vf-card vf-docform-section" aria-labelledby="doc-section-help">
            <div className="card-header"><h2 className="card-title" id="doc-section-help">Как это работает</h2></div>
            <div className="card-body">
                <ul className="vf-docform-help">
                    <li>Проект и ЦФО из шапки подставляются в операции. В операции их можно изменить.</li>
                    <li>Доход или расход — по категории ОПиУ операции.</li>
                    <li>Операция без категории не попадёт в ОПиУ.</li>
                </ul>
            </div>
        </section>
    );
}
