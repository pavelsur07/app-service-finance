import '@/styles/components/category-tree.css';
import '@/styles/components/list-bar.css';
import '@/styles/components/segment-tabs.css';
import '../common/balance-screens.css';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';
import { clip } from '@/react/shared/format/clip';
import { pluralRu } from '@/react/shared/format/plural';
import { Pagination } from '@/react/shared/ui/Pagination';
import { totalPages } from '@/react/shared/ui/pagination';
import { yearStart } from '../common/dates';
import { formatChange, formatMinor, withSymbol } from '../common/money';
import { PeriodPill } from '../common/PeriodPill';
import { balanceLabels } from '../common/periods';
import type { Period } from '../common/periods';
import { BeforeStart, ClippedStart, NotStarted } from '../common/PeriodStart';
import type { Card, CardFilters, CardKind, CardUrl } from './card.types';
import { CardAccounts, CardTable } from './CardTable';
import { DIRECTIONS, hasFilters } from './cardUrl';

export interface CardViewProps {
    kind: CardKind;
    card: Card;
    url: CardUrl;
    onPeriod: (period: Period) => void;
    onView: (view: CardUrl['view']) => void;
    onFilters: (next: Partial<CardFilters>) => void;
    onReset: () => void;
    pageHref: (page: number) => string;
    onPage: (page: number) => void;
}

const count = (n: number): string => formatDecimal(String(n), 0);

/** Содержимое карточки счёта или статьи. */
export function CardView({ kind, card, url, onPeriod, onView, onFilters, onReset, pageHref, onPage }: CardViewProps): JSX.Element {
    if (!card.initialized) {
        return <NotStarted canManage={card.canManage} />;
    }
    const { today, digits, started, startDate, amounts, accounts, moves, counts, total } = card;
    const { filters, view } = url;
    const article = kind === 'articles';
    const symbol = currencySymbol(card.currency ?? '');
    const money = (text: string): string => withSymbol(text, symbol);
    const filtered = hasFilters(filters);
    const [opening, closing] = balanceLabels(card.effectiveFrom ?? card.from, card.to);
    const year = { from: yearStart(today), to: today };
    const movesText = `${count(total)} ${pluralRu(total, ['движение', 'движения', 'движений'])}`;

    return (
        <>
            <div className="vf-br-bar">
                <PeriodPill period={card} today={today} onPick={onPeriod} />
                {started && article && view === '' && (accounts.length > 1 || filters.account_id !== '') && <AccountPill accounts={accounts} value={filters.account_id} onPick={(id) => onFilters({ account_id: id })} />}
                {started && article && (
                    <div className="ms-md-auto vf-cd-views">
                        <div className="vf-seg vf-dl-tabs" role="group" aria-label="Что показать">
                            <button type="button" className={view === '' ? 'active' : undefined} aria-pressed={view === ''} onClick={() => onView('')}>Движения<span className="vf-dl-n">{count(moves)}</span></button>
                            <button type="button" className={view === 'accounts' ? 'active' : undefined} aria-pressed={view === 'accounts'} onClick={() => onView('accounts')}>Счета статьи<span className="vf-dl-n">{count(accounts.length)}</span></button>
                        </div>
                    </div>
                )}
            </div>
            {!started ? startDate !== null && <BeforeStart startDate={startDate} today={today} onPick={onPeriod} /> : (
                <>
                    <dl className="vf-cd-sum">
                        <div><dt>{opening}</dt><dd>{money(formatMinor(BigInt(amounts.opening), digits))}</dd></div>
                        <div className="is-turn"><dt>Увеличение</dt><dd>{amounts.increase === '0' ? '—' : money(formatChange(BigInt(amounts.increase), digits))}</dd></div>
                        <div className="is-turn"><dt>Уменьшение</dt><dd>{amounts.decrease === '0' ? '—' : money(formatChange(-BigInt(amounts.decrease), digits))}</dd></div>
                        <div><dt>{closing}</dt><dd>{money(formatMinor(BigInt(amounts.closing), digits))}</dd></div>
                    </dl>
                    <ClippedStart from={card.from} effectiveFrom={card.effectiveFrom ?? card.from} text="остаток на начало показан" />
                    {view === 'accounts' ? <CardAccounts card={card} /> : moves === 0 ? (
                        <div className="vf-ops-empty">
                            <div className="vf-ops-empty__title">За период движений нет</div>
                            <div className="vf-ops-empty__hint">Остаток не менялся.</div>
                            {(card.from !== year.from || card.to !== year.to) && <button type="button" className="btn" onClick={() => onPeriod(year)}>Показать с начала года</button>}
                        </div>
                    ) : (
                        <>
                            <div className="vf-cd-bar">
                                <SearchBox key={filters.search} value={filters.search} placeholder="Номер, основание или счёт" ariaLabel="Найти движение" onSubmit={(search) => onFilters({ search })} />
                                <div className="vf-seg vf-dl-tabs" role="group" aria-label="Какие движения показать">
                                    {DIRECTIONS.map((item) => (
                                        <button key={item.id} type="button" className={item.id === filters.direction ? 'active' : undefined} aria-pressed={item.id === filters.direction} onClick={() => onFilters({ direction: item.id })}>
                                            {item.label}<span className="vf-dl-n">{count(counts[item.count])}</span>
                                        </button>
                                    ))}
                                </div>
                                {filtered && <button type="button" className="btn btn-link vf-dl-reset" onClick={onReset}>Сбросить</button>}
                                <span className="vf-cat-total" role="status">{filtered ? `Найдено: ${movesText} на ${money(formatChange(BigInt(card.found), digits))}` : movesText}</span>
                            </div>
                            {total === 0 ? (
                                <div className="vf-ops-empty">
                                    <div className="vf-ops-empty__title">Движения не найдены</div>
                                    <div className="vf-ops-empty__hint">Измените запрос или фильтр.</div>
                                    <button type="button" className="btn" onClick={onReset}>Сбросить</button>
                                </div>
                            ) : (
                                <>
                                    <CardTable card={card} withAccount={article} withOpening={!filtered && card.page === totalPages(total, card.perPage)} />
                                    {total > card.perPage && <div className="card-footer"><Pagination page={card.page} perPage={card.perPage} total={total} hrefFor={pageHref} onPage={onPage} /></div>}
                                </>
                            )}
                        </>
                    )}
                </>
            )}
        </>
    );
}

function AccountPill({ accounts, value, onPick }: { accounts: Card['accounts']; value: string; onPick: (id: string) => void }): JSX.Element {
    const name = accounts.find(({ id }) => id === value)?.name ?? '';

    return (
        <FilterPill label={value === '' ? 'Счёт' : `Счёт: ${clip(name)}`} active={value !== ''} dialogLabel="Фильтр: счёт" popClassName="vf-ops-pop--sm">
            {(close) => (
                <ListPicker
                    items={accounts.map(({ id, name: label }) => ({ id, label }))}
                    selectedId={value}
                    allLabel="Все счета"
                    search={accounts.length > 8 ? { placeholder: 'Найти счёт', ariaLabel: 'Найти счёт', emptyText: 'Счёт не найден. Проверьте название.' } : undefined}
                    onSelect={(item) => { close(); onPick(item?.id ?? ''); }}
                />
            )}
        </FilterPill>
    );
}
