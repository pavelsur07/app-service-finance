import '@/styles/components/category-tree.css';
import '@/styles/components/list-bar.css';
import '@/styles/components/segment-tabs.css';
import '../common/balance-screens.css';
import { formatDecimal } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { Pagination } from '@/react/shared/ui/Pagination';
import { PAGES } from '../document/document.api';
import type { JournalFilters, JournalPage, JournalPageProps, JournalStatus, JournalUrl } from './journal.types';
import { JournalFilterBar } from './JournalFilterBar';
import { JournalTable } from './JournalTable';
import type { JournalTableProps } from './JournalTable';
import { hasFilters, TABS } from './journalUrl';

export interface JournalViewProps extends JournalPageProps, Pick<JournalTableProps, 'onDelete'> {
    journal: JournalPage;
    /** Ответ относится к текущему адресу; прежний список виден, пока грузится новый. */
    fresh: boolean;
    url: JournalUrl;
    onFilters: (next: Partial<JournalFilters>) => void;
    onReset: () => void;
    onStatus: (status: JournalStatus) => void;
    pageHref: (page: number) => string;
    onPage: (page: number) => void;
}

const EMPTY: Record<JournalStatus, { title: string; hint: string }> = {
    '': { title: 'Документов нет', hint: '' },
    draft: { title: 'Черновиков нет', hint: 'Все документы проведены.' },
    posted: { title: 'Проведённых документов нет', hint: 'Черновики не меняют остатки.' },
};

/** Содержимое карточки «Документы баланса». */
export function JournalView(props: JournalViewProps): JSX.Element {
    const { journal, url, fresh, permissions, onReset } = props;
    const { counts, total, items } = journal;
    // Счётчики прежнего ответа не говорят, что журнал пуст.
    const filtered = hasFilters(url.filters) || !fresh;

    if (counts.all === 0 && !filtered) {
        return (
            <div className="vf-br-start">
                <h2>Документов пока нет</h2>
                <p>Документ меняет остатки счетов: поступление товара, покупка оборудования, корректировка. Первым вводят начальные остатки.</p>
                {permissions.prepare && <a className="btn btn-primary" href={PAGES.create}><i className="ti ti-plus me-1" aria-hidden="true" />Ввести начальные остатки</a>}
            </div>
        );
    }

    return (
        <>
            <JournalFilterBar today={props.today} accounts={props.accounts} authors={props.authors} filters={url.filters} onChange={props.onFilters} onReset={onReset} />
            <div className="vf-dl-bar vf-dl-bar--sub">
                <div className="vf-seg vf-dl-tabs" role="group" aria-label="Статус документа">
                    {TABS.map((tab) => (
                        <button key={tab.id} type="button" className={tab.id === url.status ? 'active' : undefined} aria-pressed={tab.id === url.status} onClick={() => props.onStatus(tab.id)}>
                            {tab.label}<span className="vf-dl-n">{formatDecimal(String(counts[tab.count]), 0)}</span>
                        </button>
                    ))}
                </div>
                <span className="vf-cat-total" role="status">{`${formatDecimal(String(total), 0)} ${pluralRu(total, ['документ', 'документа', 'документов'])}`}</span>
            </div>
            {items.length > 0 ? (
                <>
                    <JournalTable items={items} currency={props.currency} digits={props.digits} permissions={permissions} onDelete={props.onDelete} />
                    {total > journal.perPage && <div className="card-footer"><Pagination page={journal.page} perPage={journal.perPage} total={total} hrefFor={props.pageHref} onPage={props.onPage} /></div>}
                </>
            ) : filtered ? (
                <div className="vf-ops-empty">
                    <div className="vf-ops-empty__title">Документы не найдены</div>
                    <div className="vf-ops-empty__hint">Измените запрос или фильтры.</div>
                    <button type="button" className="btn" onClick={onReset}>Сбросить фильтры</button>
                </div>
            ) : (
                <div className="vf-ops-empty">
                    <div className="vf-ops-empty__title">{EMPTY[url.status].title}</div>
                    <div className="vf-ops-empty__hint">{EMPTY[url.status].hint}</div>
                </div>
            )}
        </>
    );
}
