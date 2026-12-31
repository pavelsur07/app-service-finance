import { useEffect, useMemo, useState } from 'react';
import { createPortal } from 'react-dom';
import { useOpenBranches } from '@/react/shared/category-tree/useOpenBranches';
import { currencySymbol } from '@/react/shared/format/amount';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { LoadState } from '@/react/shared/ui/LoadState';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { formatMinor, withSymbol } from '../common/money';
import { AccountDialog } from './AccountDialog';
import { AccountsView } from './AccountsView';
import { ArchiveDialog } from './ArchiveDialog';
import { LIST_URL, ROUTES } from './accounts.api';
import type { AccountList, AccountRow, AccountsPageProps, AccountsUrl } from './accounts.types';
import { groupIds, isUnfolded, readUrl, revealed, selectAccounts, tabCounts, toSearch, totals, treeRows } from './accountsTree';
import { RebuildDialog } from './RebuildDialog';

const EMPTY: Pick<AccountList, 'articles' | 'accounts'> = { articles: [], accounts: [] };

export interface AccountsWidgetProps extends AccountsPageProps {
    /** Места серверной страницы: кнопки шапки и сообщение над карточкой. */
    slots: { actions: HTMLElement | null; notice: HTMLElement | null };
}

/** Экран «Счета учёта»: отбор и окна — в адресе, раскрытие — в браузере, после изменений список перечитывается. */
export function AccountsWidget({ companyId, csrfToken, canManage, slots }: AccountsWidgetProps): JSX.Element {
    const resource = useResource<AccountList>(LIST_URL);
    const { state: url, navigate } = useUrlState<AccountsUrl>(readUrl, toSearch);
    const branches = useOpenBranches(`vf.balance-accounts.open.${companyId}`);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [archiving, setArchiving] = useState<AccountRow | null>(null);
    const [rebuilding, setRebuilding] = useState(false);

    // Последний загруженный список: открытое окно счёта переживает неудачное перечитывание.
    const [latest, setLatest] = useState<AccountList | null>(null);
    useEffect(() => {
        if (resource.data !== null) {
            setLatest(resource.data);
        }
    }, [resource.data]);
    const list = resource.data ?? latest;
    const { articles, accounts } = list ?? EMPTY;
    const open = useMemo(() => new Set(branches.ids ?? articles.filter((item) => item.parentId === null).map((item) => item.id)), [branches.ids, articles]);
    const selected = useMemo(() => selectAccounts(articles, accounts, url.tab, url.query), [articles, accounts, url.tab, url.query]);
    const rows = useMemo(() => treeRows(articles, accounts, selected, open, url.query, url.tab), [articles, accounts, selected, open, url.query, url.tab]);
    const groups = useMemo(() => groupIds(articles, selected), [articles, selected]);
    const allOpen = groups.length > 0 && groups.every((id) => open.has(id));
    const edited = url.edit === null ? null : (accounts.find((item) => item.id === url.edit) ?? null);

    // Ссылка на счёт, который изменить нельзя: окна нет, причина — над карточкой.
    const blocked = canManage && url.edit !== null && resource.data !== null && (edited === null || edited.archived)
        ? { variant: 'warning' as const, text: edited === null ? 'Счёт не найден.' : `Счёт «${edited.name}» в архиве. Верните его из архива, чтобы изменить.` }
        : null;

    const go = (next: Partial<AccountsUrl>): void => navigate({ ...url, ...next }, true);
    const done = (text: string): void => {
        setNotice({ variant: 'success', text });
        resource.reload();
    };
    const openDialog = (next: Partial<AccountsUrl>): void => {
        setNotice(null);
        go(next);
    };
    const closeForm = (): void => go({ create: false, edit: null });

    return (
        <>
            {slots.actions !== null && canManage && createPortal(
                <>
                    <button type="button" className="btn btn-primary" onClick={() => openDialog({ create: true, edit: null })}><i className="ti ti-plus me-1" aria-hidden="true" />Создать счёт</button>
                    <div className="vf-ac-headmenu">
                        <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn vf-ops-icon vf-cat-more" ariaLabel="Другие действия">
                            {(close) => (
                                <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); setNotice(null); setRebuilding(true); }}>
                                    <i className="ti ti-refresh me-2" aria-hidden="true" />Восстановить остатки из журнала…
                                </button>
                            )}
                        </DropdownMenu>
                    </div>
                </>,
                slots.actions,
            )}
            {slots.notice !== null && createPortal(<NoticeBar notice={notice ?? blocked} onClose={() => { setNotice(null); closeForm(); }} />, slots.notice)}
            <LoadState
                resource={resource}
                inCard
                resetHref={ROUTES.index}
                notFound={{ href: ROUTES.index, label: 'Обновить страницу' }}
                skeleton={<TableSkeleton label="Загружаю счета" columns={['Счёт', 'Код', 'Остаток']} />}
            >
                {(loaded) => (
                    <AccountsView
                            list={loaded}
                            url={url}
                            onUrl={go}
                            counts={tabCounts(loaded.accounts)}
                            found={selected.length}
                            totals={totals(loaded.articles, loaded.accounts)}
                            rows={rows}
                            unfolded={isUnfolded(url.tab, url.query)}
                            allOpen={allOpen}
                            onToggleAll={() => branches.set(allOpen ? [...open].filter((id) => !groups.includes(id)) : [...new Set([...open, ...groups])])}
                            onToggle={(id) => branches.set(open.has(id) ? [...open].filter((item) => item !== id) : [...open, id])}
                            onEdit={(account) => openDialog({ create: false, edit: account.id })}
                            onArchive={(account) => { setNotice(null); setArchiving(account); }}
                        />
                )}
            </LoadState>
            {canManage && list !== null && (url.create || (edited !== null && !edited.archived)) && (
                <AccountDialog
                    key={edited?.id ?? 'new'}
                    account={url.create ? null : edited}
                    list={list}
                    csrfToken={csrfToken}
                    onSaved={(form) => {
                        // Сохранённый счёт виден: отбор снят, ветка раскрыта.
                        branches.set(revealed(articles, [...open], form.articleId));
                        navigate({ tab: 'active', query: '', create: false, edit: null }, true);
                        done(url.create ? `Счёт «${form.name.trim()}» создан с нулевым остатком.` : `Счёт «${form.name.trim()}» сохранён.`);
                    }}
                    onDeleted={(account) => { closeForm(); done(`Счёт «${account.name}» удалён.`); }}
                    onRefresh={resource.reload}
                    onClose={closeForm}
                />
            )}
            {archiving !== null && resource.data !== null && (
                <ArchiveDialog
                    account={archiving}
                    balance={BigInt(archiving.balance) === 0n ? null : withSymbol(formatMinor(BigInt(archiving.balance), resource.data.digits), currencySymbol(resource.data.currency))}
                    csrfToken={csrfToken}
                    onDone={() => { setArchiving(null); done(`Счёт «${archiving.name}» ${archiving.archived ? 'возвращён из архива.' : 'в архиве.'}`); }}
                    onClose={() => setArchiving(null)}
                />
            )}
            {rebuilding && <RebuildDialog csrfToken={csrfToken} onDone={() => { setRebuilding(false); done('Остатки сверены с журналом и восстановлены.'); }} onClose={() => setRebuilding(false)} />}
        </>
    );
}
