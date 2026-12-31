import '@/styles/components/category-tree.css';
import '@/styles/components/balance-totals.css';
import '../common/balance-screens.css';
import { isSearch, parentIds } from '@/react/shared/category-tree/tree';
import { currencySymbol } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { formatChange } from '../common/money';
import { PeriodPill } from '../common/PeriodPill';
import type { Period } from '../common/periods';
import { BeforeStart, ClippedStart, NotStarted } from '../common/PeriodStart';
import { TotalsBar } from '../common/TotalsBar';
import type { Movements, MovementsUrl, Turnover } from './movements.types';
import { MovementsTable } from './MovementsTable';
import { foundRows, isMoved, sections, shownNodes } from './movementsTree';

export interface MovementsViewProps {
    movements: Movements;
    url: MovementsUrl;
    /** Свёрнутые группы; по умолчанию раскрыты все. */
    closed: readonly string[];
    onClosed: (ids: readonly string[]) => void;
    onPeriod: (period: Period) => void;
    onSearch: (q: string) => void;
    onAll: (all: boolean) => void;
}

/** Содержимое карточки «Движения». */
export function MovementsView({ movements, url, closed, onClosed, onPeriod, onSearch, onAll }: MovementsViewProps): JSX.Element {
    if (!movements.initialized) {
        return <NotStarted canManage={movements.canManage} />;
    }
    const { rows, digits, started, startDate, today } = movements;
    const nodes = shownNodes(rows, url.all);
    const groups = parentIds(nodes);
    const allOpen = !groups.some((id) => closed.includes(id));
    const searching = isSearch(url.q);
    const found = searching ? foundRows(rows, url.q) : null;
    const still = rows.filter((row) => row.kind === 'account' && !isMoved(row.amounts)).length;
    const note = ({ opening, closing }: Turnover): string => (opening === closing ? 'без изменений за период' : `${formatChange(BigInt(closing) - BigInt(opening), digits)} за период`);

    return (
        <>
            <div className="vf-br-bar">
                <PeriodPill period={movements} today={today} onPick={onPeriod} />
                {started && (
                    <>
                        <div className="vf-ops-search">
                            <span className="vf-ops-search__submit" aria-hidden="true"><i className="ti ti-search" /></span>
                            <input type="search" className="form-control" placeholder="Счёт или статья" aria-label="Найти счёт" value={url.q} onChange={(e) => onSearch(e.target.value)} />
                        </div>
                        {!searching && groups.length > 0 && (
                            <button type="button" className="btn ms-auto" onClick={() => onClosed(allOpen ? [...new Set([...closed, ...groups])] : closed.filter((id) => !groups.includes(id)))}>
                                <i className={`ti ${allOpen ? 'ti-chevrons-up' : 'ti-chevrons-down'} me-1`} aria-hidden="true" />{allOpen ? 'Свернуть все' : 'Развернуть все'}
                            </button>
                        )}
                    </>
                )}
            </div>
            {!started ? startDate !== null && <BeforeStart startDate={startDate} today={today} onPick={onPeriod} /> : (
                <>
                    <TotalsBar
                        sides={[{ name: 'Актив', amounts: movements.asset }, { name: 'Пассив', amounts: movements.passive }].map(({ name, amounts }) => ({ name, amount: BigInt(amounts.closing), note: note(amounts) }))}
                        difference={BigInt(movements.difference)}
                        digits={digits}
                        symbol={currencySymbol(movements.currency ?? '')}
                        drafts={movements.drafts}
                        date={movements.to}
                    />
                    <ClippedStart from={movements.from} effectiveFrom={movements.effectiveFrom ?? movements.from} text="остатки на начало показаны" />
                    {found?.length === 0 ? (
                        <div className="vf-ops-empty">
                            <div className="vf-ops-empty__title">Счета не найдены</div>
                            <div className="vf-ops-empty__hint">Проверьте название счёта или статьи.</div>
                            <button type="button" className="btn" onClick={() => onSearch('')}>Сбросить поиск</button>
                        </div>
                    ) : found === null && nodes.length === 0 ? (
                        <div className="vf-ops-empty">
                            <div className="vf-ops-empty__title">{rows.length === 0 ? 'Счетов пока нет' : 'За период движений нет'}</div>
                            <div className="vf-ops-empty__hint">{rows.length === 0 ? 'Добавьте их в «Счетах учёта».' : 'Остатки не менялись. Выберите другой период или посмотрите все счета.'}</div>
                            {rows.length > 0 && <button type="button" className="btn" onClick={() => onAll(true)}>Показать все счета</button>}
                        </div>
                    ) : (
                        <>
                            <MovementsTable
                                movements={movements}
                                sections={sections(movements, nodes, new Set(closed))}
                                found={found}
                                onToggle={(id) => onClosed(closed.includes(id) ? closed.filter((item) => item !== id) : [...closed, id])}
                            />
                            {!searching && still > 0 && (
                                <div className="vf-mv-foot">
                                    <span>{url.all ? 'Показаны все счета' : `Без движений: ${still} ${pluralRu(still, ['счёт', 'счёта', 'счетов'])}`}</span>
                                    <button type="button" className="btn btn-link p-0" onClick={() => onAll(!url.all)}>{url.all ? 'Скрыть счета без движений' : 'Показать'}</button>
                                </div>
                            )}
                        </>
                    )}
                </>
            )}
        </>
    );
}
