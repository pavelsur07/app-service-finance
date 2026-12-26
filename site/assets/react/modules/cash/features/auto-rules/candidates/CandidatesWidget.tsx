import { useMemo, useRef, useState } from 'react';
import { BlockSkeleton, LoadState } from '../common/LoadState';
import { API_URLS, autoRulesApi } from '../common/autoRules.api';
import type { Candidates } from '../common/autoRules.api';
import { errorText, NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { PageHeader } from '../common/PageHeader';
import { paramCodec } from '../common/params';
import { ROUTES } from '../common/routes';
import { useResource } from '@/react/shared/lib/useResource';
import { useScrollToHash } from '../common/useScrollToHash';
import type { CandidatesPageProps } from '../types';
import { CandidatesView } from './CandidatesView';
import type { CandidateAction } from './CandidatesView';

const candidatesParams = paramCodec(['search', 'rule'] as const);

/**
 * «Кандидаты правил»: `?search`/`?rule` и якоря `#phrase-search`, `#phrase-review`, `#verified-candidates`
 * — обычные ссылки; отклонение и поиск фразы — без перезагрузки, итог — уведомлением вверху.
 */
export function CandidatesWidget({ csrfToken, canWrite }: CandidatesPageProps): JSX.Element {
    const [search] = useState(() => candidatesParams.toSearch(candidatesParams.read(window.location.search)));
    const resource = useResource<Candidates>(API_URLS.candidates(search));
    const api = useMemo(() => autoRulesApi(csrfToken), [csrfToken]);
    const rootRef = useRef<HTMLDivElement>(null);
    const [notice, setNotice] = useState<Notice | null>(null);
    // Одно действие за раз: второе нажатие не уйдёт, пока не пришёл ответ первого.
    const [busy, setBusy] = useState<string | null>(null);
    useScrollToHash(resource.data !== null);

    const run = (id: string, request: () => Promise<Notice>): void => {
        if (busy !== null) {
            return;
        }
        setBusy(id);
        setNotice(null);
        request()
            .then(setNotice, (e: unknown) => setNotice({ variant: 'danger', text: errorText(e) }))
            .finally(() => {
                setBusy(null);
                resource.reload();
                rootRef.current?.scrollIntoView({ block: 'start' });
            });
    };

    const onAction = (action: CandidateAction): void => {
        switch (action.kind) {
            case 'dismiss':
                run(action.id, () => api.dismissCandidate(action.key, action.search).then(({ message }) => ({ variant: 'success', text: message })));
                break;
            case 'phrase':
                run(action.id, () => api.requestPhrase(action.request).then(({ tone, message }) => ({ variant: tone, text: message })));
                break;
        }
    };

    return (
        <div ref={rootRef}>
            <PageHeader title="Кандидаты правил" pretitle="Автоправила ДДС" actions={<a href={ROUTES.index()} className="btn btn-outline-secondary">К списку правил</a>} />
            <div className="container-xl mt-3">
                <NoticeBar notice={notice} onClose={() => setNotice(null)} />
                <LoadState
                    resource={resource}
                    resetHref={ROUTES.candidates()}
                    skeleton={<><BlockSkeleton label="Загружаю кандидатов" lines={4} /><BlockSkeleton label="Загружаю проверенных кандидатов" /></>}
                >
                    {(data) => <CandidatesView data={data} canWrite={canWrite} busy={busy} onAction={onAction} />}
                </LoadState>
            </div>
        </div>
    );
}
