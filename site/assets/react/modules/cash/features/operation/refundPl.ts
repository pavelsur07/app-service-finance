import type { RefundChoice, RefundPl } from './operation.api';

type Plan = Pick<RefundPl, 'direction' | 'original' | 'refund'>;

/** Что признаём по исходной оплате. */
const kindOf = (plan: Pick<RefundPl, 'direction'>): string => (plan.direction === 'OUTFLOW' ? 'расход' : 'доход');

export function decisionLabel(plan: Pick<RefundPl, 'direction'>, decision: NonNullable<RefundPl['decision']>): string {
    return { reverse: 'Сторно подтверждено', keep: `Сохранён ${kindOf(plan)}`, exclude: 'Возврат не влияет на ОПиУ' }[decision];
}

/** Подпись кнопки зависит от того, какие документы уже есть. */
export function choiceLabel(plan: Plan, choice: RefundChoice): string {
    const kind = kindOf(plan);
    const source = plan.original.document !== null;
    const reversal = plan.refund.document !== null;
    switch (choice) {
        case 'exclude':
            return 'Не влияет на ОПиУ';
        case 'keep':
            return `${source ? 'Сохранить' : 'Создать'} ${kind} без сторно`;
        case 'balance':
            return 'Признать остаток';
        case 'reset':
            return 'Отменить решение';
        case 'reverse':
            if (source) {
                return reversal ? 'Связать документы' : 'Сторнировать';
            }

            return reversal ? `Создать ${kind} и связать со сторно` : `Создать ${kind} и сторно`;
    }
}

export function choiceNote(plan: Plan, choice: RefundChoice): string | null {
    if (choice === 'exclude') {
        return 'Документы не создаются. Если останется сумма к признанию, её можно будет учесть отдельно.';
    }
    if (choice === 'reset') {
        return 'Документы и их влияние на прибыль сохранятся.';
    }

    return choice === 'reverse' && plan.original.document !== null && plan.refund.document !== null ? 'Оба документа уже проведены. Повторных проводок не будет.' : null;
}
