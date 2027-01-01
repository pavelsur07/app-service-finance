import { CHARGE_TYPES } from '../common/dealRoutes.api';
import { FormFooter } from '../common/FormFooter';
import { kinds, type CostSettings } from '../common/kinds';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { ROUTES } from '../charge-types/chargeTypes.api';
import type { TypeState } from './type';
import type { Fields } from '../common/useSave';
import '../common/deals.css';
interface Props {
    state: TypeState;
    dirty: boolean;
    change: (patch: Partial<TypeState>) => void;
    submit: () => Promise<void>;
    autoCode: boolean;
    autoCat: boolean;
    saved: boolean;
    notice: (show: boolean) => void;
    canFinanceWrite: boolean;
    edit: boolean;
    categories: CostSettings['categories'] | null;
    busy: boolean;
    fields: Fields;
    message: string;
}
export function ChargeTypeFormView({
    state,
    dirty,
    change,
    submit,
    autoCode,
    autoCat,
    saved,
    notice,
    canFinanceWrite,
    edit,
    categories,
    busy,
    fields,
    message,
}: Props) {
    const back = CHARGE_TYPES;
    const id = state.expenseCategoryId;
    const missing = id && !categories?.some((c) => c.id === id);
    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <ol className="breadcrumb">
                        <li className="breadcrumb-item">Сделки</li>
                        <li className="breadcrumb-item">
                            <a href={back}>Типы расходов</a>
                        </li>
                        <li className="breadcrumb-item active">{edit ? state.name : 'Новый тип'}</li>
                    </ol>
                    <h1>{edit ? 'Изменить тип расходов' : 'Новый тип расходов'}</h1>
                </div>
            </div>
            <form
                className="vf-ctf"
                noValidate
                onSubmit={(e) => {
                    e.preventDefault();
                    void submit();
                }}
            >
                {saved && (
                    <NoticeBar notice={{ text: 'Изменения сохранены', variant: 'success' }} onClose={() => notice(false)} />
                )}
                {message && !Object.keys(fields).length && (
                    <div className="alert alert-danger" role="alert">
                        {message}
                    </div>
                )}
                <div className="card">
                    <fieldset disabled={busy} className="card-body">
                        <div className="mb-3">
                            <label className="form-label" htmlFor="name">
                                Название<span className="vf-docform-req">*</span>
                            </label>
                            <input
                                id="name"
                                className={'form-control' + (fields.name ? ' is-invalid' : '')}
                                required
                                maxLength={255}
                                value={state.name}
                                onChange={(e) => change({ name: e.target.value })}
                            />
                            {fields.name ? (
                                <div className="invalid-feedback">{fields.name}</div>
                            ) : (
                                <div className="form-hint">Так тип увидят в списке расходов сделки.</div>
                            )}
                        </div>
                        <div className="mb-3">
                            <label className="form-label" htmlFor="code">
                                Код<span className="vf-docform-req">*</span>
                            </label>
                            <input
                                id="code"
                                className={'form-control vf-ctf-code' + (fields.code ? ' is-invalid' : '')}
                                required
                                maxLength={64}
                                value={state.code}
                                onChange={(e) => change({ code: e.target.value })}
                            />
                            {fields.code ? (
                                <div className="invalid-feedback" role="alert">
                                    {fields.code}{' '}
                                    {fields.existingId && (
                                        <a href={ROUTES.edit(fields.existingId)}>
                                            Открыть «{fields.existingName ?? state.code}»
                                        </a>
                                    )}
                                </div>
                            ) : (
                                <div className="form-hint">
                                    {autoCode && state.code && 'Заполнен по названию — можно изменить. '}Латиница, цифры и
                                    «_», уникален в компании. Нужен для импорта и интеграций.
                                </div>
                            )}
                        </div>
                        <fieldset className="mb-3">
                            <legend className="form-label">
                                Вид расхода<span className="vf-docform-req">*</span>
                            </legend>
                            <div className="vf-ctf-kinds">
                                {kinds.map((k) => (
                                    <label key={k.id} className={'vf-ctf-kind' + (state.kind === k.id ? ' is-on' : '')}>
                                        <input
                                            name="kind"
                                            type="radio"
                                            className="visually-hidden"
                                            checked={state.kind === k.id}
                                            onChange={() => change({ kind: k.id })}
                                        />
                                        <i className={'ti ' + k.icon} />
                                        <span className="vf-ctf-kind__t">{k.label}</span>
                                        <span className="vf-ctf-kind__h">{k.hint}</span>
                                    </label>
                                ))}
                            </div>
                            {fields.kind && <div className="invalid-feedback d-block">{fields.kind}</div>}
                        </fieldset>
                        {categories && (
                            <div className="mb-3">
                                <label className="form-label" htmlFor="category">
                                    Статья ОПиУ по умолчанию
                                </label>
                                <select
                                    id="category"
                                    disabled={!canFinanceWrite}
                                    className={'form-select' + (fields.expenseCategoryId ? ' is-invalid' : '')}
                                    value={id}
                                    onChange={(e) => change({ expenseCategoryId: e.target.value })}
                                >
                                    <option value="">Выбирать при проведении</option>
                                    {missing && (
                                        <option value={id} disabled>
                                            Статья удалена
                                        </option>
                                    )}
                                    {categories.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name}
                                        </option>
                                    ))}
                                </select>
                                {fields.expenseCategoryId ? (
                                    <div className="invalid-feedback">{fields.expenseCategoryId}</div>
                                ) : (
                                    <div className="form-hint">
                                        {autoCat && id && 'Подобрана по виду расхода. '}Подставится в расход сделки — в
                                        конкретной сделке её можно заменить. «Выбирать при проведении» — статью укажут в
                                        сделке.
                                    </div>
                                )}
                            </div>
                        )}
                        {edit && (
                            <div className="vf-ctf-switch">
                                <label className="form-check form-switch mb-0">
                                    <input
                                        type="checkbox"
                                        className="form-check-input"
                                        checked={state.isActive}
                                        onChange={(e) => change({ isActive: e.target.checked })}
                                    />
                                    <span className="form-check-label">Активен</span>
                                </label>
                                <div className="form-hint">
                                    Отключённый тип не предлагается в новых расходах. Старые сделки не меняются.
                                </div>
                            </div>
                        )}
                    </fieldset>
                </div>
                <FormFooter {...{ busy, dirty, back }} createLabel={edit ? undefined : 'Создать тип'} />
            </form>
        </>
    );
}
