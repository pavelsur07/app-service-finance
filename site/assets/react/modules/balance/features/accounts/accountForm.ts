import type { ReferenceItem } from '@/react/shared/reference-picker/model';
import type { AccountRow, ArticleRow } from './accounts.types';

export interface AccountForm {
    name: string;
    articleId: string;
    code: string;
    allowNegative: boolean;
}

export type FieldName = 'name' | 'articleId' | 'code';
export type FieldErrors = Partial<Record<FieldName, string>>;
export const FIELDS: readonly FieldName[] = ['name', 'articleId', 'code'];

export const formOf = (account: AccountRow | null): AccountForm => ({
    name: account?.name ?? '',
    articleId: account?.articleId ?? '',
    code: account?.code ?? '',
    allowNegative: account?.allowNegative ?? false,
});

export const isDirty = (form: AccountForm, account: AccountRow | null): boolean => {
    const initial = formOf(account);

    return form.name !== initial.name || form.articleId !== initial.articleId || form.code !== initial.code || form.allowNegative !== initial.allowNegative;
};

/** Обязательные поля и занятый код — до запроса; сервер проверяет всё ещё раз. */
export function validate(form: AccountForm, account: AccountRow | null, accounts: readonly AccountRow[]): FieldErrors {
    const errors: FieldErrors = {};
    const code = form.code.trim();
    const owner = accounts.find((item) => item.code === code && item.id !== account?.id);
    if (form.name.trim() === '') {
        errors.name = 'Укажите название.';
    }
    if (form.articleId === '') {
        errors.articleId = 'Выберите статью.';
    }
    if (code === '') {
        errors.code = 'Укажите код.';
    } else if (owner !== undefined) {
        errors.code = `Код уже занят счётом «${owner.name}».`;
    }

    return errors;
}

export function articleGroups(articles: readonly ArticleRow[]): ReferenceItem[] {
    const active = articles.filter(item => !item.archived);
    const ids = new Set(active.map(item => item.id));
    return [
        ...['asset', 'passive'].filter(side => active.some(item => item.type === side)).map(id => ({
            id, name: id === 'asset' ? 'Актив' : 'Пассив', selectable: false,
        })),
        ...active.map(item => ({
            id: item.id, name: item.name, parentId: item.parentId && ids.has(item.parentId) ? item.parentId : item.type,
            selectable: item.kind === 'article',
        })),
    ];
}
