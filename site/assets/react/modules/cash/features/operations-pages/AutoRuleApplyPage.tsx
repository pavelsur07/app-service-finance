import { ApiError, apiFetch } from '@/api/client';
import { EmptyState } from '@/react/shared/ui/EmptyState';
import { useEffect, useState } from 'react';
import { navClick } from '@/react/shared/lib/navClick';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import { pageOf, pageParam, paramCodec } from '../auto-rules/common/params';
import type { Params } from '../auto-rules/common/params';
import { ROUTES } from '../transactions-list/transactions.api';
import { dateTimeRu } from './format';
import { API_URLS, confirmRun } from './operationsPages.api';
import type { AutoRuleRun, RecentRuns } from './operationsPages.api';
import { PageShell } from './PageShell';
import { RunForm } from './RunForm';
import { RunResult } from './RunResult';
import type { AutoRuleApplyPageProps } from './types';
import { useActive } from './useActive';

type Key = 'run' | 'edit' | 'page';
/** `run` — предпросмотр или итог запуска, `edit` — форма с его выборкой, без них — новая выборка. */
const codec = paramCodec<Key>(['run', 'edit', 'page']);
const START = { href: ROUTES.autoRuleApply, label: 'К новой выборке' };

interface RunPanelProps {
    runId: string;
    page: number;
    csrfToken: string;
    hrefFor: (next: Params<Key>) => string;
    navigate: (next: Params<Key>) => void;
    onNotice: (notice: Notice | null) => void;
    onConfirmed: () => void;
}

function RunPanel({ runId, page, csrfToken, hrefFor, navigate, onNotice, onConfirmed }: RunPanelProps): JSX.Element {
    const url = API_URLS.run(runId, page);
    const resource = useResource<AutoRuleRun>(url);
    const [progress, setProgress] = useState<{ initial: AutoRuleRun; latest: AutoRuleRun } | null>(null);
    const [busy, setBusy] = useState(false);
    const active = useActive();
    const { currentData, reload } = resource;
    const displayed = progress && progress.initial === currentData ? progress.latest : currentData;
    // Фоновый GET не переводит всю таблицу в inert и не отнимает фокус.
    useEffect(() => {
        if (busy || !currentData || !displayed?.confirmed_at || displayed.pending <= 0) return;
        const controller = new AbortController();
        const { signal } = controller;
        let running = false;
        const refresh = async (): Promise<void> => {
            if (document.hidden || running) return;
            running = true;
            try {
                const latest = await apiFetch<AutoRuleRun>(url, { signal });
                if (!signal.aborted) setProgress({ initial: currentData, latest });
            } catch (error) {
                // На сетевом сбое и 5xx остаётся последний результат до следующей попытки.
                if (!signal.aborted && error instanceof ApiError && error.status >= 400 && error.status < 500) reload();
            } finally {
                running = false;
            }
        };
        const timer = window.setInterval(refresh, 3000);
        document.addEventListener('visibilitychange', refresh);
        return () => {
            controller.abort();
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', refresh);
        };
    }, [busy, currentData, displayed, reload, url]);
    const confirm = (confirmReplace: boolean): void => {
        if (busy) return;
        setBusy(true);
        onNotice(null);
        confirmRun(runId, confirmReplace, csrfToken).then(
            () => {
                onConfirmed();
                if (active()) {
                    onNotice({ variant: 'success', text: 'Запуск подтверждён.' });
                    resource.reload();
                }
            },
            (e: unknown) => active() && onNotice({ variant: 'danger', text: errorText(e) }),
        ).finally(() => setBusy(false));
    };

    return (
        <LoadState resource={resource} skeleton={<BlockSkeleton label="Загружаю запуск" lines={6} />} resetHref={hrefFor({ run: runId })} notFound={START} inCard>
            {(run) => (
                <RunResult
                    run={displayed ?? run}
                    busy={busy || resource.loading}
                    onConfirm={confirm}
                    onReload={resource.reload}
                    editHref={hrefFor({ edit: runId })}
                    onEdit={() => navigate({ edit: runId })}
                    pageHref={(next) => hrefFor({ run: runId, page: pageParam(next) })}
                    onPage={(next) => navigate({ run: runId, page: pageParam(next) })}
                />
            )}
        </LoadState>
    );
}

type FormPanelProps = Pick<AutoRuleApplyPageProps, 'accounts' | 'rules' | 'csrfToken'> & { onCreated: (runId: string) => void };

function EditPanel({ runId, ...form }: FormPanelProps & { runId: string }): JSX.Element {
    const resource = useResource<AutoRuleRun>(API_URLS.run(runId));

    return (
        <LoadState resource={resource} skeleton={<BlockSkeleton label="Загружаю выборку" lines={6} />} resetHref={START.href} notFound={START} inCard>
            {(run) => <RunForm initial={run.filter} {...form} />}
        </LoadState>
    );
}

/** Вкладка «Авто-правило применено»: выборка → предпросмотр → подтверждение → итог. */
export function AutoRuleApplyPage({ accounts, rules, defaultPeriod, csrfToken, canWrite }: AutoRuleApplyPageProps): JSX.Element {
    const { state, navigate, hrefFor } = useUrlState(codec.read, codec.toSearch);
    const recent = useResource<RecentRuns>(API_URLS.runs);
    const [notice, setNotice] = useState<Notice | null>(null);
    // Уведомление относится к своему запуску: «Назад» браузера его убирает.
    useEffect(() => setNotice(null), [state.run, state.edit]);
    const go = (next: Params<Key>): void => {
        setNotice(null);
        navigate(next);
        window.scrollTo({ top: 0 });
    };
    const form = { accounts, rules, csrfToken, onCreated: (run: string) => go({ run }) };

    return (
        <>
            <PageShell
                tab="auto-rule-apply"
                title="Пересчёт автоправил"
                lead="Рассчитайте, что изменят автоправила за период, проверьте план и подтвердите запуск."
                notice={notice}
                onNoticeClose={() => setNotice(null)}
            >
                {state.run !== undefined ? (
                    <RunPanel
                        key={state.run}
                        runId={state.run}
                        page={pageOf(state.page)}
                        csrfToken={csrfToken}
                        hrefFor={hrefFor}
                        navigate={go}
                        onNotice={setNotice}
                        onConfirmed={recent.reload}
                    />
                ) : !canWrite ? (
                    <EmptyState title="Пересчёт недоступен" hint="Нужно право изменения в разделе «Финансы». Итоги прошлых запусков — ниже." />
                ) : state.edit !== undefined ? (
                    <EditPanel key={state.edit} runId={state.edit} {...form} />
                ) : (
                    <RunForm initial={{ ...defaultPeriod, mode: 'safe', accounts: [], rules: [] }} {...form} />
                )}
            </PageShell>

            {recent.error !== null && (
                <div className="alert alert-danger d-flex align-items-center justify-content-between gap-2" role="alert">
                    <span>Последние запуски: {recent.error}</span>
                    <button type="button" className="btn btn-sm" onClick={recent.reload}>Повторить</button>
                </div>
            )}
            {recent.data !== null && recent.data.items.length > 0 && (
                <section className="card">
                    <div>
                        <div className="vf-cx-h"><h2>Последние запуски</h2></div>
                        <ul className="list-unstyled mb-0">
                            {recent.data.items.map((run) => (
                                <li className="vf-cx-row" key={run.id}>
                                    <a href={hrefFor({ run: run.id })} aria-current={run.id === state.run ? 'true' : undefined} onClick={navClick(() => go({ run: run.id }))}>{dateTimeRu(run.confirmed_at, true)}</a>
                                </li>
                            ))}
                        </ul>
                    </div>
                </section>
            )}
        </>
    );
}
