/** Пропсы острова `cash-operation-pages`: `data-page` выбирает страницу. */
export interface PageProps {
    /** CSRF-токен `cash_api` для изменяющих `/api/cash/*`. */
    csrfToken: string;
    /** `module.finance.write`: без него поля только для чтения и кнопок изменения нет. */
    canWrite: boolean;
}

export interface OperationPageProps extends PageProps {
    id: string;
}
