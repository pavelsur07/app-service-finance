import { useState } from 'react';
import { Modal } from '@/react/shared/ui/Modal';
import { levels, type EventRow } from './model';
import type { ReactNode } from 'react';
interface LevelProps {
    value: string;
    onChange: (level: string) => void;
    max?: string;
    label: string;
}
export function Level({ value, onChange, max = 'write', label }: LevelProps) {
    return (
        <select
            aria-label={label}
            className="form-select"
            value={value}
            onChange={(e) => onChange(e.target.value)}
        >
            {Object.entries(levels)
                .filter(([id]) => max === 'write' || id !== 'write')
                .map(([id, title]) => (
                    <option key={id} value={id}>
                        {title}
                    </option>
                ))}
        </select>
    );
}
interface ConfirmProps {
    title: string;
    children: ReactNode;
    run: () => Promise<unknown>;
    disabled?: boolean;
}
export function Confirm({ title, children, run, disabled = false }: ConfirmProps) {
    const [open, show] = useState(false);
    const [busy, set] = useState(false);
    return (
        <>
            <button
                type="button"
                className="btn btn-outline-primary"
                disabled={disabled}
                onClick={() => show(true)}
            >
                {title}
            </button>
            {open && (
                <Modal
                    title={title}
                    busy={busy}
                    scrollable
                    onClose={() => show(false)}
                    footer={
                        <>
                            <button type="button" className="btn" disabled={busy} onClick={() => show(false)}>
                                Отмена
                            </button>
                            <button
                                type="button"
                                className="btn btn-primary"
                                disabled={busy}
                                onClick={() => {
                                    set(true);
                                    void run()
                                        .catch(() => {})
                                        .finally(() => {
                                            set(false);
                                            show(false);
                                        });
                                }}
                            >
                                Подтвердить
                            </button>
                        </>
                    }
                >
                    {children}
                </Modal>
            )}
        </>
    );
}
const names: Record<string, string> = {
    propose: 'Заявка на подключение',
    approve: 'Заявка принята',
    reject: 'Заявка отклонена',
    withdraw: 'Заявка отменена',
    consent_update: 'Согласие изменено',
    admin_link: 'Компании привязаны',
    system_link: 'Компании привязаны',
    decline: 'Отказ от приглашения',
    request: 'Запрошено расширение доступа',
    terminate: 'Обслуживание прекращено',
    invite_client: 'Приглашение клиента',
    invite_team: 'Приглашение сотрудника',
    cancel: 'Приглашение отменено',
    join: 'Вступление в команду',
    dismiss: 'Исключение из команды',
    pause: 'Пауза',
    resume: 'Возобновление',
    revoke: 'Отзыв',
    expire: 'Истечение договора',
    cash_entry: 'Ввод ДДС',
    admin_enable: 'Аутсорсинг включён',
    admin_suspend: 'Аутсорсинг приостановлен',
    admin_rename: 'Название изменено',
    assign_read: 'Назначено чтение',
    assign_write: 'Назначен ввод',
    assign_none: 'Назначение снято',
    allow_write: 'Разрешён ввод',
    allow_read: 'Разрешено чтение',
    limit_read: 'Ограничено чтением',
    limit_none: 'Доступ закрыт',
};
interface HistoryProps {
    rows: EventRow[];
}
export function History({ rows }: HistoryProps) {
    return rows.length ? (
        <ul className="list-group list-group-flush">
            {rows.map((h, i) => (
                <li className="list-group-item px-0" key={i}>
                    <strong>{names[h.event] ?? h.event}</strong> {h.name}
                    <div className="text-secondary small">
                        {[h.recorded_at, h.actor, h.employee].filter(Boolean).join(' · ')}
                    </div>
                </li>
            ))}
        </ul>
    ) : (
        <p className="text-secondary">Событий пока нет</p>
    );
}
