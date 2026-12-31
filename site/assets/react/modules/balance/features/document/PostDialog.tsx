import { useState } from 'react';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import { formatShort, withSymbol } from '../common/money';
import { balanceAfter, balanceNow, balanceOf, negativeLines } from './documentForm';
import type { DocumentForm, Rules } from './documentForm';
import { isConflict, ReloadLink } from './ReloadLink';

export interface PostDialogProps {
    form: DocumentForm;
    rules: Rules;
    /** Ошибка запроса остаётся в окне; успех и отказ, показанный на странице, окно закрывают. */
    onConfirm: (confirmZero: boolean) => Promise<void>;
    onClose: () => void;
}

/** «Провести документ?» с изменением остатков; пустые начальные остатки — с явным подтверждением. */
export function PostDialog({ form, rules, onConfirm, onClose }: PostDialogProps): JSX.Element {
    const [zero, setZero] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<{ text: string; conflict: boolean } | null>(null);
    const { filled } = balanceOf(form, rules);
    const opening = form.kind === 'opening';
    const empty = opening && filled.length === 0;
    const confirm = (): void => {
        setBusy(true);
        setError(null);
        onConfirm(zero).then(onClose, (e: unknown) => {
            setBusy(false);
            setError({ text: errorText(e), conflict: isConflict(e) });
        });
    };

    return (
        <Modal
            title="Провести документ?"
            onClose={onClose}
            busy={busy}
            scrollable
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="button" className="btn btn-primary" disabled={busy || (empty && !zero)} onClick={confirm} data-autofocus>{busy ? 'Провожу…' : 'Провести'}</button>
                </>
            }
        >
            {filled.length > 0 && (
                <>
                    <div>Остатки изменятся:</div>
                    <table className="vf-bd-eff">
                        <tbody>
                            {filled.map((line) => {
                                const account = rules.accounts.get(line.accountId);

                                return account !== undefined && (
                                    <tr key={line.key}>
                                        <td>{account.name}</td>
                                        <td>{formatShort(balanceNow(form, account), rules.digits)} → {withSymbol(formatShort(balanceAfter(form, line, rules) ?? 0n, rules.digits), rules.symbol)}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </>
            )}
            {negativeLines(form, rules).length > 0 && <div className="alert alert-warning" role="status">Остаток уходит в минус. Если к моменту проведения это не изменится, сервис откажет, а черновик сохранится.</div>}
            {empty && (
                <label className="form-check mb-3">
                    <input type="checkbox" className="form-check-input" checked={zero} disabled={busy} onChange={(event) => setZero(event.target.checked)} />
                    <span className="form-check-label">Подтверждаю начало учёта с нулевыми остатками</span>
                </label>
            )}
            {opening ? 'После проведения начальные остатки нельзя изменить или сторнировать. Ошибку исправит только корректировка.' : 'После проведения документ нельзя изменить — только сторнировать.'}
            {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert"><div>{error.text}{error.conflict && <ReloadLink />}</div></div>}
        </Modal>
    );
}
