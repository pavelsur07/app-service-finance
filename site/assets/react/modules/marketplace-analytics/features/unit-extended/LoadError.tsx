export interface LoadErrorProps {
    text: string;
    /** Идёт повторный запрос: прежняя ошибка остаётся до ответа. */
    loading: boolean;
    /** Сервер отклонил параметры: повтор не поможет, нужно сменить отбор. */
    invalid: boolean;
    onRetry: () => void;
}

/** Ошибка загрузки блока страницы с повтором. */
export function LoadError({ text, loading, invalid, onRetry }: LoadErrorProps): JSX.Element {
    return (
        <div className="alert alert-danger mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2" role="alert">
            <span>{text}</span>
            {!invalid && <button type="button" className="btn btn-sm" disabled={loading} onClick={onRetry}>Повторить</button>}
        </div>
    );
}
