import { useEffect, useRef, useState } from 'react';
import { useNextNotice } from '@/react/shared/lib/nextNotice';
import { useResource } from '@/react/shared/lib/useResource';
import type { Notice } from '@/react/shared/ui/Notice';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import type { OperationPageProps } from '../operation/types';
import { ROUTES } from '../transactions-list/transactions.api';
import { API_URLS, IMPORT_ROUTES } from './import.api';
import type { Job } from './import.api';
import { ImportShell } from './ImportShell';
import { Totals } from './Totals';

const STATUSES: Readonly<Record<Job['status'], string>> = { queued: 'В очереди', processing: 'Обрабатывается', done: 'Завершён', failed: 'Завершён с ошибкой' };
const isRunning = (job: Job): boolean => job.status === 'queued' || job.status === 'processing';
/** Первые две минуты — каждые 3 секунды, потом реже. */
const delay = (attempt: number): number => (attempt < 40 ? 3000 : 15000);

/** Ход и результат импорта файла: пока задание идёт, страница обновляется сама. */
export function ResultPage({ id }: OperationPageProps): JSX.Element {
    const resource = useResource<Job>(API_URLS.job(id));
    const { data, loading, denied, notFound, reload } = resource;
    // Сорвавшийся опрос не убирает последний ответ и не прекращает обновление.
    const [job, setJob] = useState<Job | null>(null);
    if (data !== null && data !== job) {
        setJob(data);
    }
    // Доступа или задания больше нет (сменили компанию): опрос прекращается, экран говорит почему.
    if ((denied || notFound) && job !== null) {
        setJob(null);
    }
    const attempt = useRef(0);
    const arrived = useNextNotice();
    const [notice, setNotice] = useState<Notice | null>(arrived === null ? null : { variant: 'warning', text: arrived });

    useEffect(() => {
        if (job === null || loading || !isRunning(job)) {
            return undefined;
        }
        const timer = window.setTimeout(reload, delay(attempt.current));
        attempt.current += 1;

        return () => window.clearTimeout(timer);
    }, [job, loading, reload]);

    return (
        <ImportShell title="Результат импорта" lead={job?.file_name} notice={notice} onNoticeClose={() => setNotice(null)}>
            {/* Перечитывание идёт в фоне: прежние числа не бледнеют и остаются доступны. */}
            {job !== null ? <JobCard job={job} /> : (
                <LoadState resource={resource} skeleton={<BlockSkeleton label="Загружаю результат" lines={6} />} resetHref={IMPORT_ROUTES.logs} notFound={{ href: IMPORT_ROUTES.logs, label: 'К журналу импортов' }}>
                    {() => null}
                </LoadState>
            )}
        </ImportShell>
    );
}

function JobCard({ job }: { job: Job }): JSX.Element {
    const { plan } = job;

    return (
        <div className="card">
            <div className="card-header"><h2 className="card-title" role="status">Состояние: {STATUSES[job.status]}</h2></div>
            {isRunning(job) && <div className="alert alert-info m-3 mb-0">Импорт ещё идёт, страница обновится сама. Её можно закрыть: результат останется в журнале.</div>}
            {job.status === 'failed' && <div className="alert alert-danger m-3 mb-0" role="alert">Импорт завершён с ошибкой, часть операций могла записаться. Проверьте журнал импортов, прежде чем загружать файл снова.</div>}
            {plan === null && !isRunning(job) && <div className="alert alert-warning m-3 mb-0">Подробный план недоступен. Показаны сохранённые результаты.</div>}
            <Totals
                rows={[
                    ['Создано операций', job.created],
                    ['Обновлено описаний', job.updated],
                    ['Конфликтов при обновлении описаний', job.update_conflicts],
                    ['Уже появились после предпросмотра', job.already_present],
                    ['Конфликтов при создании', job.creation_conflicts],
                    ...(plan === null ? [] : [
                        ['Без изменений', plan.unchanged],
                        ['Не выбрано обновлений', plan.not_selected],
                        ['Конфликтов в плане', plan.conflict],
                        ['Строк с ошибками', plan.invalid],
                    ] as const),
                ]}
            />
            <div className="card-footer btn-list">
                {job.created > 0 && job.import_log_id !== null && <a href={IMPORT_ROUTES.assign(job.import_log_id)} className="btn btn-primary">Разнести операции</a>}
                <a href={ROUTES.index} className="btn">К операциям</a>
                <a href={`${IMPORT_ROUTES.logs}?source=cash%3Afile`} className="btn">Журнал импортов</a>
                <a href={IMPORT_ROUTES.file} className="btn">Новый импорт</a>
            </div>
        </div>
    );
}
