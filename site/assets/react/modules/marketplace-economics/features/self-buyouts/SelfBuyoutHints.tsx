import { useState } from 'react';
import { Amount } from '@/react/shared/ui/Amount';
import { day } from './format';
import { listingTitle } from './selfBuyouts';
import type { SelfBuyoutHint } from './self-buyouts.types';
import type { HintsState } from './useSelfBuyouts';

const FIRST = 5;

interface Props {
    hints: HintsState;
    canWrite: boolean;
    channelLabels: Readonly<Record<string, string>>;
    onMark: (hint: SelfBuyoutHint) => void;
}

/** Блок «Похоже на самовыкуп»: неотмеченные продажи много дешевле обычной цены. Подсказок нет — блока нет. */
export function SelfBuyoutHints({ hints, canWrite, channelLabels, onMark }: Props): JSX.Element | null {
    const [all, setAll] = useState(false);
    if (hints.error !== null) {
        return (
            <p className="text-secondary small mb-3" role="status">
                Не удалось проверить продажи, похожие на самовыкуп.{' '}
                <button type="button" className="btn btn-link btn-sm p-0 align-baseline" onClick={hints.reload}>Повторить</button>
            </p>
        );
    }
    if (hints.items.length === 0) {
        return null;
    }
    const shown = all ? hints.items : hints.items.slice(0, FIRST);

    return (
        <section className={`card mb-3${hints.loading ? ' opacity-50' : ''}`} aria-busy={hints.loading} aria-labelledby="self-buyout-hints">
            <div className="card-body pb-2">
                <h2 className="h3 mb-1" id="self-buyout-hints">Похоже на самовыкуп: {hints.total}</h2>
                <p className="text-secondary small mb-0">
                    Продажи дешевле 20 % обычной цены товара. В расчёте это обычные продажи, пока вы их не отметите. Выкупы с
                    небольшой скидкой сюда не попадают.
                </p>
            </div>
            <div className="table-responsive">
                <table className="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th>Дата</th>
                            <th>Товар</th>
                            <th className="text-end">Штук</th>
                            <th className="text-end">Цена продажи, ₽</th>
                            <th className="text-end">Обычная цена, ₽</th>
                            {canWrite && <th className="w-1"><span className="visually-hidden">Действия</span></th>}
                        </tr>
                    </thead>
                    <tbody>
                        {shown.map((hint) => {
                            const { title, meta } = listingTitle(hint.listing, channelLabels);

                            return (
                                <tr key={`${hint.listing.id}|${hint.date}|${hint.price}`}>
                                    <td className="text-nowrap">{day(hint.date)}</td>
                                    <td>
                                        <div>{title}</div>
                                        {meta !== '' && <div className="text-secondary small">{meta}</div>}
                                    </td>
                                    <td className="text-end">{hint.quantity}</td>
                                    <td className="text-end"><Amount value={hint.price} /></td>
                                    <td className="text-end text-secondary"><Amount value={hint.usual_price} /></td>
                                    {canWrite && (
                                        <td>
                                            <button type="button" className="btn btn-sm" disabled={hints.loading} aria-label={`Отметить самовыкуп: ${title}, ${day(hint.date)}`} onClick={() => onMark(hint)}>
                                                Отметить
                                            </button>
                                        </td>
                                    )}
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
            {hints.items.length > FIRST && (
                <div className="card-footer py-2">
                    <button type="button" className="btn btn-link btn-sm p-0" aria-expanded={all} onClick={() => setAll(!all)}>
                        {all ? 'Свернуть' : `Показать все: ${hints.items.length}`}
                    </button>
                    {all && hints.total > hints.items.length && <span className="text-secondary small ms-2">Показаны последние {hints.items.length} из {hints.total}.</span>}
                </div>
            )}
        </section>
    );
}
