import { plOptions } from '../common/references';
import { CHARGE_TYPES } from '../common/dealRoutes.api';
import { useState } from 'react';
import { useSave } from '../common/useSave';
import type { ChargeType, CostSettings } from '../common/kinds';
import { LIST_URL } from '../charge-types/chargeTypes.api';
import { codeFromName, defaultArticle, type TypeState } from './type';
import { ChargeTypeFormView } from './ChargeTypeFormView';
export interface ChargeTypeFormProps {
    item: ChargeType | null;
    csrfToken: string;
    costSettings: CostSettings | null;
    canFinanceWrite: boolean;
}
export function ChargeTypeFormWidget({ item, csrfToken, costSettings, canFinanceWrite }: ChargeTypeFormProps) {
    const categories = costSettings?.categories.filter((c) => c.flow === 'EXPENSE') ?? [];
    const [base, setBase] = useState<TypeState>(() => ({
        name: item?.name ?? '',
        code: item?.code ?? '',
        isActive: item?.is_active ?? true,
        kind: item?.kind ?? 'goods',
        expenseCategoryId: item
            ? (costSettings?.expenseMappings[item.id] ?? '')
            : canFinanceWrite
              ? defaultArticle('goods', categories)
              : '',
    }));
    const [state, set] = useState(base),
        [autoCode, codeAuto] = useState(!item),
        [autoCat, catAuto] = useState(!item);
    const [saved, notice] = useState(false);
    const save = useSave<ChargeType>(csrfToken);
    const dirty = JSON.stringify(base) !== JSON.stringify(state);
    function change(patch: Partial<TypeState>) {
        notice(false);
        save.fail({});
        const next = { ...state, ...patch };
        if (patch.code !== undefined) {
            codeAuto(false);
            next.code = patch.code
                .toUpperCase()
                .replace(/[^A-Z0-9_]/g, '')
                .slice(0, 64);
        }
        if (patch.name !== undefined && autoCode) next.code = codeFromName(patch.name);
        if (patch.expenseCategoryId !== undefined) catAuto(false);
        if (patch.kind && autoCat && canFinanceWrite) next.expenseCategoryId = defaultArticle(patch.kind, categories);
        set(next);
    }
    async function submit() {
        if (save.busy || (item && !dirty)) return;
        notice(false);
        const { expenseCategoryId, ...body } = state;
        body.name = body.name.trim();
        const errors: Record<string, string> = {};
        if (!body.name) errors.name = 'Укажите название.';
        if (!/^[A-Z0-9_]{1,64}$/.test(body.code)) errors.code = 'Укажите код из латинских букв, цифр и «_».';
        if (Object.keys(errors).length) {
            save.fail(errors);
            return;
        }
        const result = await save.submit(
            item ? LIST_URL + '/' + item.id : LIST_URL,
            {
                ...body,
                ...(canFinanceWrite ? { expenseCategoryId: expenseCategoryId || null } : {}),
                ...(canFinanceWrite && item ? { previousCategoryId: base.expenseCategoryId || null } : {}),
            },
            item ? 'PUT' : 'POST',
        );
        if (!result) return;
        const next = { ...state, name: result.name };
        setBase(next);
        set(next);
        if (!item) save.redirect(CHARGE_TYPES + '?created=1');
        else notice(true);
    }
    return (
        <ChargeTypeFormView
            {...{ state, dirty, change, submit, autoCode, autoCat, saved, notice, canFinanceWrite }}
            edit={Boolean(item)}
            categories={costSettings ? plOptions(costSettings,'EXPENSE') : null}
            busy={save.busy}
            fields={save.fields}
            message={save.message}
        />
    );
}
