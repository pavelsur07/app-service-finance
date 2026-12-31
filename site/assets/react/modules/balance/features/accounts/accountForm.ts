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

export interface ArticleGroup {
    label: string;
    options: { id: string; label: string }[];
}

/** Действующие конечные статьи по сторонам баланса. */
export function articleGroups(articles: readonly ArticleRow[]): ArticleGroup[] {
    const index = new Map(articles.map((item) => [item.id, item]));
    // Корневая группа в подписи не нужна: сторона уже названа в заголовке списка.
    const label = (item: ArticleRow): string => {
        const parent = index.get(item.parentId ?? '');

        return parent === undefined || parent.parentId === null ? item.name : `${parent.name} / ${item.name}`;
    };

    const options = (type: ArticleRow['type']): ArticleGroup['options'] => {
        const rows = articles.filter((item) => item.kind === 'article' && !item.archived && item.type === type);
        const counts = new Map<string, number>();
        rows.forEach((item) => counts.set(label(item), (counts.get(label(item)) ?? 0) + 1));

        // Одинаковые подписи из разных групп различает полный путь.
        return rows.map((item) => ({ id: item.id, label: (counts.get(label(item)) ?? 0) > 1 ? item.path : label(item) }));
    };

    return ([['Актив', 'asset'], ['Пассив', 'passive']] as const)
        .map(([side, type]) => ({ label: side, options: options(type) }))
        .filter((group) => group.options.length > 0);
}
