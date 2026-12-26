import { useEffect, useMemo, useRef, useState } from 'react';
import { defaultPeriod } from '@/react/shared/period/periodPresets';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { API_URLS, autoRulesApi } from '../common/autoRules.api';
import type { RuleList, RuleListItem } from '../common/autoRules.api';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import type { Notice } from '@/react/shared/ui/Notice';
import { pageParam, patchParams } from '../common/params';
import { useResource } from '@/react/shared/lib/useResource';
import type { ListPageProps } from '../types';
import { appliedChips, listParams, RULE_TEXTS } from './filters';
import type { ListKey, ListParams } from './filters';
import { AutoRulesListView } from './AutoRulesListView';

type Dialog = { kind: 'disable' | 'delete'; rule: RuleListItem };

/** Остров «Автоправила ДДС»: фильтры и страница в адресе, отключение и удаление — окна с подтверждением. */
export function AutoRulesListWidget(props: ListPageProps): JSX.Element {
    const url = useUrlState(listParams.read, listParams.toSearch);
    const params = url.state;
    const search = listParams.toSearch(params);
    const resource = useResource<RuleList>(API_URLS.list(search));
    const api = useMemo(() => autoRulesApi(props.csrfToken), [props.csrfToken]);
    const fallback = useMemo(() => defaultPeriod(), []);
    const rootRef = useRef<HTMLDivElement>(null);
    const [dialog, setDialog] = useState<Dialog | null>(null);
    const [notice, setNotice] = useState<Notice | null>(null);
    // Окно относится к адресу, на котором открыто: «Назад» и смена фильтров его закрывают.
    useEffect(() => setDialog(null), [search]);

    const data = resource.data;
    const period = {
        from: params.from ?? data?.filters.from ?? fallback.from,
        to: params.to ?? data?.filters.to ?? fallback.to,
    };
    const navigate = (next: ListParams): void => {
        setNotice(null);
        url.navigate(next);
    };
    const setFilters = (patch: ListParams): void => navigate(patchParams(params, { ...patch, page: '' }));
    const without = (keys: readonly ListKey[]): ListParams => patchParams(params, Object.fromEntries([...keys, 'page'].map((k) => [k, ''])));
    const options = data?.options ?? null;
    const chips = appliedChips(params, {
        categories: props.categories,
        status: options?.status ?? [],
        action: options?.action ?? [],
        operationType: options?.operation_type ?? [],
    });

    const act = (request: Promise<unknown>, done: string): Promise<void> => request.then(() => {
        setNotice({ variant: 'success', text: done });
        resource.reload();
        rootRef.current?.scrollIntoView({ block: 'nearest' });
    });

    return (
        <div ref={rootRef}>
            <AutoRulesListView
                canWrite={props.canWrite}
                notice={notice}
                onNoticeClose={() => setNotice(null)}
                params={params}
                period={period}
                categories={props.categories}
                options={options}
                onFilters={setFilters}
                applied={chips.map((chip) => {
                    const next = without(chip.keys);

                    return { label: chip.label, href: url.hrefFor(next), onRemove: () => navigate(next) };
                })}
                resetHref={url.hrefFor({})}
                onResetAll={() => navigate({})}
                showAllHref={url.hrefFor({ status: 'all' })}
                onShowAll={() => navigate({ status: 'all' })}
                resource={resource}
                pageHref={(page) => url.hrefFor(patchParams(params, { page: pageParam(page) }))}
                onPage={(page) => {
                    navigate(patchParams(params, { page: pageParam(page) }));
                    rootRef.current?.scrollIntoView({ block: 'start' });
                }}
                onDisable={(rule) => setDialog({ kind: 'disable', rule })}
                onDelete={(rule) => setDialog({ kind: 'delete', rule })}
            />

            {dialog?.kind === 'disable' && (
                <ConfirmDialog
                    text={RULE_TEXTS.disableConfirm(dialog.rule.name)}
                    confirmLabel="Отключить"
                    busyLabel="Отключаю…"
                    confirmClass="btn-warning"
                    onConfirm={() => act(api.disable(dialog.rule.id), RULE_TEXTS.disabled(dialog.rule.name))}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog?.kind === 'delete' && (
                <ConfirmDialog
                    text={RULE_TEXTS.deleteConfirm(dialog.rule.name)}
                    confirmLabel="Удалить"
                    busyLabel="Удаляю…"
                    confirmClass="btn-danger"
                    onConfirm={() => act(api.remove(dialog.rule.id), RULE_TEXTS.deleted(dialog.rule.name))}
                    onClose={() => setDialog(null)}
                />
            )}
        </div>
    );
}
