import { useEffect, useRef, useState } from 'react';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { useResource } from '@/react/shared/lib/useResource';
import { LoadState, BlockSkeleton } from '@/react/shared/ui/LoadState';
import { PageHeader } from '@/react/shared/ui/PageHeader';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { Modal } from '@/react/shared/ui/Modal';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { Amount } from '@/react/shared/ui/Amount';
import { api, list, report, changeStatus } from './accounts.api';
import type { Accounts, Account, Props } from './accounts.api';
import { read, serialize } from './accounts';
import { AccountForm } from './AccountForm';
import { AccountsView } from './AccountsView';

export function AccountsWidget(props: Props): JSX.Element {
    const url = useUrlState(read, serialize);
    const { q, closed } = url.state;
    const resource = useResource<Accounts>(api + '?' + new URLSearchParams({ q, closed: String(closed) }).toString());
    const [edit, setEdit] = useState<string | null>(props.create ? 'new' : props.editId);
    const [target, setTarget] = useState<Account | null>(null);
    const [notice, setNotice] = useState('');
    const request = useRef<AbortController | null>(null);
    useEffect(() => () => request.current?.abort(), []);
    const close = (): void => {
        if (props.create || props.editId) {
            window.location.assign(list + serialize(url.state));
            return;
        }
        setEdit(null);
        setTarget(null);
    };
    const saved = (message: string): void => {
        close();
        setNotice(message);
        resource.reload();
    };
    const status = async (account: Account): Promise<void> => {
        if (request.current) return;
        const controller = new AbortController();
        request.current = controller;
        try {
            await changeStatus(account, props.csrfToken, controller.signal);
            setNotice(account.closed ? 'Счёт снова открыт.' : 'Счёт закрыт.');
            resource.reload();
        } finally {
            request.current = null;
        }
    };
    const add = props.canWrite ? (
        <button className="btn btn-primary" onClick={() => setEdit('new')} disabled={!resource.data}>
            Добавить счёт
        </button>
    ) : null;
    return (
        <>
            <PageHeader
                breadcrumbs={['Справочники', 'Счета и кассы']}
                title="Счета и кассы"
                lead="Где лежат деньги компании. По этим счетам считаются операции и остатки."
            >
                <a className="btn" href={report}>
                    Остатки за период
                </a>
                {add}
            </PageHeader>
            <NoticeBar notice={notice ? { text: notice, variant: 'success' } : null} onClose={() => setNotice('')} />
            <LoadState
                resource={{ ...resource, loading: resource.loading && resource.data === null }}
                skeleton={<BlockSkeleton label="Загрузка счетов" />}
                resetHref={list}
                notFound={{ href: list, label: 'К счетам' }}
            >
                {(data) => {
                    const account = data.accounts.find((a) => a.id === edit) ?? null;
                    return (
                        <>
                            <AccountsView
                                data={resource.currentData ?? { ...data, totals: {} }}
                                url={url}
                                types={props.types}
                                canWrite={props.canWrite}
                                onEdit={setEdit}
                                onStatus={setTarget}
                            />
                            {props.canWrite && edit && (edit === 'new' || (account && !account.closed)) && (
                                <AccountForm
                                    {...props}
                                    account={account}
                                    today={data.today}
                                    onClose={close}
                                    onSaved={() => saved(account ? 'Изменения сохранены.' : 'Счёт добавлен.')}
                                />
                            )}
                        </>
                    );
                }}
            </LoadState>
            {props.canWrite &&
                target &&
                (!target.closed && (target.bank_connected || !/^0(\.0+)?$/.test(target.balance)) ? (
                    <Modal
                        title={'Закрыть «' + target.name + '»?'}
                        onClose={close}
                        footer={
                            <button className="btn" onClick={close}>
                                Понятно
                            </button>
                        }
                    >
                        {target.bank_connected ? (
                            'Сначала отключите счёт от банка.'
                        ) : (
                            <>
                                На счёте <Amount value={target.balance} currency={target.currency} />. Закрыть можно только счёт с нулевым
                                остатком. <a href={report}>Остатки за период</a>
                            </>
                        )}
                    </Modal>
                ) : (
                    <ConfirmDialog
                        title={(target.closed ? 'Открыть' : 'Закрыть') + ' «' + target.name + '»?'}
                        text={
                            target.closed
                                ? 'Счёт снова появится в списке действующих.'
                                : 'Счёт исчезнет из выбора для новых операций и импорта. Старые операции останутся в отчётах. Счёт можно открыть снова. Если счёт привязан к 1С, снимите привязку перед закрытием, иначе загрузка всего пакета выписок будет отклонена.'
                        }
                        confirmLabel={target.closed ? 'Открыть снова' : 'Закрыть счёт'}
                        confirmClass={target.closed ? 'btn-primary' : 'btn-danger'}
                        busyLabel="Сохраняем…"
                        onClose={close}
                        onConfirm={() => status(target)}
                    />
                ))}
        </>
    );
}
