import { FieldError } from '@/react/shared/ui/FieldError';
import { useState } from 'react';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { DirectoryReference } from '@/react/shared/reference-picker/References';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import { AccountPicker } from '../common/AccountPicker';
import { isConflict } from './cash.api';
import type { CashAccount, CashRule } from './cash.types';

export interface ExceptionDialogProps {
    /** Статья, для которой добавляем исключение. */
    rule: CashRule;
    /** Ключи правил, которые уже есть. */
    taken: ReadonlySet<string>;
    accounts: readonly CashAccount[];
    onSave: (key: string, accountId: string, party: string) => Promise<void>;
    /** Настройки изменились: перечитать, окно и выбор остаются. */
    onReload: () => void;
    onClose: () => void;
}

const Required = (): JSX.Element => <span className="vf-docform-req" aria-hidden="true">*</span>;

/** Счёт для одного контрагента вместо правила статьи. */
export function ExceptionDialog({ rule, taken, accounts, onSave, onReload, onClose }: ExceptionDialogProps): JSX.Element {
    const [party, setParty] = useState<PickerItem | null>(null);
    const [accountId, setAccountId] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const key = party === null ? '' : `party:${party.id}:${rule.key.slice('category:'.length)}`;
    const exists = taken.has(key);
    const save = (): void => {
        if (party === null || accountId === null) {
            return;
        }
        setBusy(true);
        setError(null);
        onSave(key, accountId, party.label).then(onClose, (e: unknown) => {
            setBusy(false);
            setError(isConflict(e) ? 'Настройки изменились. Данные обновлены, ваш выбор сохранён — сохраните ещё раз.' : errorText(e));
            if (isConflict(e)) {
                onReload();
            }
        });
    };

    return (
        <Modal
            title={`Исключение: ${rule.name}`}
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="button" className="btn btn-primary" disabled={busy || party === null || accountId === null || exists} onClick={save}>{busy ? 'Сохраняю…' : 'Сохранить'}</button>
                </>
            }
        >
            <div className="mb-3">
                <label className="form-label" htmlFor="cash-exception-party">Контрагент<Required /></label>
                <DirectoryReference
                    allowCreate={false}
                    value={party?.id ?? ''}
                    valueLabel={party?.label}
                    placeholder="Выберите контрагента"
                    onParty={setParty}
                    buttonProps={{
                        id: 'cash-exception-party',
                        'aria-invalid': exists,
                        'aria-describedby': exists ? 'cash-exception-exists' : undefined,
                    }}
                />
                {exists && <FieldError id="cash-exception-exists" role="alert">Исключение для этого контрагента уже есть: измените его в таблице.</FieldError>}
            </div>
            <div className="form-label">Счёт баланса<Required /></div>
            <AccountPicker accounts={accounts} account={accounts.find(({ id }) => id === accountId) ?? null} recommended={rule.options} label="исключение" onSelect={setAccountId} />
            <div className="form-hint mt-2">Действует вместо правила статьи, только для этого контрагента.</div>
            {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{error}</div>}
        </Modal>
    );
}
