import { useState } from 'react';
import type { IssuedToken } from './connection.types';

/** Новый токен: показан один раз, пока открыта страница. */
export function TokenCard({ issued }: { issued: IssuedToken }): JSX.Element {
    return (
        <section className="card mb-3 border-primary" aria-label="Новый токен">
            <div className="card-body">
                <p role="status">Новый токен показан один раз. Замените токен в обработке ВФ_Обмен — прежний больше не действует.</p>
                <CopyRow label="Адрес рукопожатия" value={issued.handshake_url} />
                <CopyRow key={issued.token} label="Токен" value={issued.token} />
            </div>
        </section>
    );
}

function CopyRow({ label, value }: { label: string; value: string }): JSX.Element {
    const [hint, setHint] = useState('');
    const copy = async (): Promise<void> => {
        try {
            await navigator.clipboard.writeText(value);
            setHint('Скопировано');
        } catch {
            setHint('Не удалось скопировать — выделите текст вручную');
        }
    };

    return (
        <div className="mb-2">
            <div className="text-secondary small">{label}</div>
            <div className="d-flex flex-wrap align-items-center gap-2">
                <code className="text-break">{value}</code>
                <button type="button" className="btn btn-sm" aria-label={`Скопировать: ${label}`} onClick={() => void copy()}>Скопировать</button>
                <span className="text-secondary small" role="status">{hint}</span>
            </div>
        </div>
    );
}
