import { dealHref, saveUrl } from '../common/dealRoutes.api';
import { useState } from 'react';
import { creationKey } from '@/react/shared/lib/creationKey';
import type { DealCard } from '../deal-card/dealCard.types';
import type { FinancialCard } from '../deal-card/financial';
import type { Option } from '../deals-list/deals.types';
import type { CostSettings, ChargeType } from '../common/kinds';
import { useSave } from '../common/useSave';
import { changes, initial, validate } from './form';
import { DealFormView } from './DealFormView';
export interface DealFormProps extends Pick<NonNullable<FinancialCard['choices']>, 'projects' | 'members' | 'pairs'> {
    card: DealCard | null;
    terms: FinancialCard['terms'];
    today: string;
    types: Option[];
    channels: Option[];
    statuses: Option[];
    chargeTypes: ChargeType[];
    costSettings: CostSettings | null;
    canFinanceWrite: boolean;
    csrfToken: string;
    newPartyUrl: string;
}
export function DealFormWidget(props: DealFormProps) {
    const { card, terms, today } = props;
    const [base, setBase] = useState(() => initial(card, terms, today)),
        [state, set] = useState(base);
    const [party, setParty] = useState(card?.counterparty?.name ?? '');
    const [open, toggle] = useState(Boolean(card)),
        [saved, notice] = useState(false);
    const [requestId] = useState(creationKey);
    const save = useSave<{ id: string; number: string }>(props.csrfToken);
    const locked = Boolean(card && card.status !== 'draft');
    const patch = changes(base, state);
    const dirty = Object.keys(patch).length > 0;
    async function submit() {
        notice(false);
        const errors = validate(state, locked);
        if (Object.keys(errors).length) {
            save.fail(errors);
            return;
        }
        const result = await save.submit(
            saveUrl(card?.id),
            card ? patch : { ...patch.header, terms: patch.terms, requestId },
        );
        if (!result) {
            toggle(true);
            return;
        }
        const updated = patch.terms ? { ...state, terms: { ...state.terms, version: state.terms.version + 1 } } : state;
        setBase(updated);
        set(updated);
        if (!card) {
            save.redirect(dealHref(result.id));
            return;
        }
        notice(true);
    }
    return (
        <DealFormView
            {...{ props, state, party, setParty, open, toggle, saved, notice, locked, dirty, submit }}
            set={(next) => {
                notice(false);
                set(next);
            }}
            busy={save.busy}
            fields={save.fields}
            message={save.message}
        />
    );
}
