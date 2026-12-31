import { useState } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import { PAGES } from './cash.api';
import type { CashState, CashView } from './cash.types';
import { operationsText } from './reviewModel';

export const STOP_TEXT = 'Новые операции ДДС перестанут попадать в баланс. Проведённые документы не изменятся. Операции, внесённые, пока автопроведение выключено, после включения передайте в «Сверке».';

export interface AutomationControlProps {
    view: CashView;
    /** Состояние перечитывается: версия устарела. */
    disabled: boolean;
    /** Запись: `true` — включить от своего имени, `false` — остановить. */
    onSwitch: (enabled: boolean) => Promise<void>;
}

const label = ({ enabled, mine }: CashState): string => (!enabled ? 'Автопроведение выключено' : mine ? 'Автопроведение включено' : 'Включено другим пользователем');

/** Состояние автопроведения и его кнопка в шапке страницы. */
export function AutomationControl({ view, disabled, onSwitch }: AutomationControlProps): JSX.Element {
    const [dialog, setDialog] = useState<'start' | 'stop' | null>(null);
    const { state } = view;
    const close = (): void => setDialog(null);
    const running = state.enabled && state.mine;

    return (
        <>
            <span className={cn('badge vf-status', state.enabled ? (state.mine ? 'bg-green-lt' : 'bg-yellow-lt') : 'bg-secondary-lt')}>{label(state)}</span>
            {!state.initialized
                ? <a className="btn btn-primary" href={PAGES.opening}>Ввести начальные остатки</a>
                : <button type="button" className={cn('btn', !running && 'btn-primary')} disabled={disabled} onClick={() => setDialog(running ? 'stop' : 'start')}>{running ? 'Остановить' : state.enabled ? 'Включить от моего имени' : 'Включить'}</button>}
            {dialog === 'stop' && (
                <ConfirmDialog title="Остановить автопроведение?" text={STOP_TEXT} confirmLabel="Остановить" busyLabel="Останавливаю…" confirmClass="btn-danger" onConfirm={() => onSwitch(false)} onClose={close} />
            )}
            {dialog === 'start' && <StartDialog view={view} onStart={() => onSwitch(true)} onClose={close} />}
        </>
    );
}

function StartDialog({ view: { state, unlinked, operations }, onStart, onClose }: { view: CashView; onStart: () => Promise<void>; onClose: () => void }): JSX.Element {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const start = (): void => {
        setBusy(true);
        setError(null);
        onStart().then(onClose, (e: unknown) => {
            setBusy(false);
            setError(errorText(e));
        });
    };
    const conditions = [
        [true, 'Начальные остатки проведены'],
        [unlinked.length === 0, unlinked.length === 0 ? 'Денежные счета связаны со счетами баланса' : `Нет связи со счётом баланса: ${unlinked.map(({ name }) => name).join(', ')}`],
        [operations === 0, operations === 0 ? 'Все операции разобраны' : `Без счёта: ${operationsText(operations)} — они останутся в «Разборе»`],
    ] as const;

    return (
        <Modal
            title={state.enabled ? 'Включить от вашего имени?' : 'Включить автопроведение?'}
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="button" className="btn btn-primary" disabled={busy} onClick={start} data-autofocus>{busy ? 'Включаю…' : 'Включить'}</button>
                </>
            }
        >
            <ul className="vf-bk-conds">
                {conditions.map(([ok, text]) => (
                    <li key={text} className={ok ? 'is-ok' : 'is-bad'}><i className={`ti ${ok ? 'ti-circle-check' : 'ti-alert-triangle'}`} aria-hidden="true" /><span>{text}</span></li>
                ))}
            </ul>
            Новые операции ДДС будут проводиться от вашего имени по правилам. Прошлые операции передают отдельно, в «Сверке».
            {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{error}</div>}
        </Modal>
    );
}
