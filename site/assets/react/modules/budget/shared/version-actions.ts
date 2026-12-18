import type { BudgetStatus, BudgetVersion } from './budget-page.types';

export const READ_ONLY_HINT = 'Роль «Чтение»: изменять варианты нельзя';

export interface StatusAction {
    target: BudgetStatus;
    label: string;
    title: string;
    text: string;
    reason: string | null;
}

export function statusAction(version: BudgetVersion, canWrite: boolean, isOwner: boolean): StatusAction {
    const name = version.name;
    switch (version.status) {
        case 'draft':
            return {
                target: 'approved',
                label: 'Утвердить',
                title: `Утвердить «${name}»?`,
                text: 'Утверждённый вариант не редактируется; с ним сравнивается факт.',
                reason: !canWrite ? READ_ONLY_HINT : isOwner ? null : 'Утверждает только владелец компании',
            };
        case 'approved':
            return {
                target: 'draft',
                label: 'Вернуть в черновик',
                title: `Вернуть «${name}» в черновик?`,
                text: 'Вариант снова можно будет править; утверждённого варианта на год не останется.',
                reason: !canWrite ? READ_ONLY_HINT : isOwner ? null : 'Возвращает в черновик только владелец компании',
            };
        case 'archived':
            return {
                target: 'draft',
                label: 'Восстановить',
                title: `Восстановить «${name}»?`,
                text: 'Вариант вернётся в черновики.',
                reason: canWrite ? null : READ_ONLY_HINT,
            };
    }
}

export function archiveAction(version: BudgetVersion, canWrite: boolean): StatusAction {
    return {
        target: 'archived',
        label: 'В архив',
        title: `Отправить «${version.name}» в архив?`,
        text: 'Архивный вариант можно восстановить.',
        reason: canWrite ? null : READ_ONLY_HINT,
    };
}
