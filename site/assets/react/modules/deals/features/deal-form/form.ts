import { toDecimal } from '../deal-card/card';
import { units, decimal, type FinancialCard } from '../deal-card/financial';
import type { DealCard } from '../deal-card/dealCard.types';
import type { Fields } from '../common/useSave';
export function emptyCharge(id: string, recognizedAt: string) {
    return {
        id,
        recognizedAt,
        chargeTypeId: '',
        amount: '',
        inputVat: '',
        comment: '',
        expenseCategoryId: '',
        deductibleVat: null as string | null,
    };
}
export type Charge = ReturnType<typeof emptyCharge>;
export function changeType(row: Charge, chargeTypeId: string, canFinanceWrite: boolean) {
    return { chargeTypeId, expenseCategoryId: canFinanceWrite && row.chargeTypeId !== chargeTypeId ? '' : row.expenseCategoryId };
}
export function initial(card: DealCard | null, t: FinancialCard['terms'], today: string) {
    return {
        header: {
            type: card?.type ?? ('' as string),
            channel: card?.channel ?? ('' as string),
            title: card?.title ?? '',
            recognizedAt: card?.recognized_at ?? today,
            counterpartyId: card?.counterparty?.id ?? '',
        },
        terms: {
            version: t?.version ?? 0,
            contractNumber: t?.contract_number ?? '',
            contractDate: t?.contract_date ?? '',
            plannedDate: t?.planned_date ?? '',
            managerId: t?.manager_id ?? '',
            projectId: t?.project_id ?? '',
            centerId: t?.center_id ?? '',
            paymentTerms: t?.payment_terms ?? '',
            comment: t?.comment ?? '',
        },
        charges:
            card?.charges.map((c) => ({
                id: c.id,
                chargeTypeId: c.charge_type_id ?? '',
                amount: c.amount,
                recognizedAt: c.recognized_at,
                inputVat: c.inputVat ?? '',
                comment: c.comment ?? '',
                expenseCategoryId: c.expenseCategoryId ?? '',
                deductibleVat: c.deductibleVat ?? null,
            })) ?? [],
    };
}
export type FormState = ReturnType<typeof initial>;
const money = /^\d{1,12}(?:\.\d{1,2})?$/;
const cents = (s: string) => (money.test(toDecimal(s)) ? units(toDecimal(s), 2) : 0n);
export function totals(rows: Charge[], sales: string) {
    let amount = 0n,
        vat = 0n,
        cost = 0n;
    for (const row of rows) {
        const sum = cents(row.amount);
        amount += sum;
        vat += cents(row.inputVat);
        cost += sum - cents(row.deductibleVat ?? '');
    }
    const margin = units(sales, 2) - cost;
    return {
        amount: decimal(amount, 2),
        cost: decimal(cost, 2),
        vat: decimal(vat, 2),
        margin: margin < 0n ? '-' + decimal(-margin, 2) : decimal(margin, 2),
    };
}
export function validate(state: FormState, locked: boolean): Fields {
    const errors: Fields = {};
    if (locked) return errors;
    if (!state.header.type) errors.type = 'Выберите тип сделки';
    if (!state.header.channel) errors.channel = 'Выберите канал';
    if (!state.header.recognizedAt) errors.recognizedAt = 'Укажите дату признания';
    for (const row of state.charges) {
        const key = 'charges[' + row.id + '].';
        if (!row.chargeTypeId) errors[key + 'chargeTypeId'] = 'Выберите тип расхода';
        if (!row.recognizedAt) errors[key + 'recognizedAt'] = 'Укажите дату';
        if (cents(row.amount) <= 0n) errors[key + 'amount'] = 'Укажите сумму больше нуля с точностью до копейки';
        if (row.inputVat && (!money.test(toDecimal(row.inputVat)) || cents(row.inputVat) >= cents(row.amount)))
            errors[key + 'inputVat'] = 'НДС должен быть меньше суммы';
        if (row.deductibleVat !== null && (!row.inputVat || cents(row.inputVat) < cents(row.deductibleVat)))
            errors[key + 'inputVat'] = 'НДС не может быть ниже вычета';
    }
    return errors;
}
const nullable = (fields: Record<string, string | number>) =>
    Object.fromEntries(Object.entries(fields).map(([k, v]) => [k, v === '' ? null : v]));
export function changes(base: FormState, next: FormState) {
    const different = (part: keyof FormState) => JSON.stringify(base[part]) !== JSON.stringify(next[part]);
    return {
        ...(different('header') ? { header: nullable(next.header) } : {}),
        ...(different('terms') ? { terms: nullable(next.terms) } : {}),
        ...(different('charges')
            ? {
                  charges: next.charges.map((c) =>
                      nullable({
                          id: c.id,
                          chargeTypeId: c.chargeTypeId,
                          recognizedAt: c.recognizedAt,
                          amount: toDecimal(c.amount),
                          inputVat: toDecimal(c.inputVat),
                          comment: c.comment,
                          expenseCategoryId: c.expenseCategoryId,
                      }),
                  ),
              }
            : {}),
    };
}
