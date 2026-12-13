import { useState } from 'react';
import type { FormEvent } from 'react';

export interface SearchBoxProps {
    /** Применённая строка поиска. Чтобы поле сбрасывалось вместе с фильтром, ставьте её и в `key`. */
    value: string;
    placeholder: string;
    ariaLabel: string;
    /** Enter или кнопка-лупа; строка без пробелов по краям, пустая — поиск снят. */
    onSubmit: (query: string) => void;
}

/** Поиск строки фильтров `.vf-ops-search`: применяется по Enter, а не на каждую букву. */
export function SearchBox({ value, placeholder, ariaLabel, onSubmit }: SearchBoxProps): JSX.Element {
    const [draft, setDraft] = useState(value);
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        onSubmit(draft.trim());
    };

    return (
        <form className="vf-ops-search" role="search" onSubmit={submit}>
            <button type="submit" className="vf-ops-search__submit" aria-label="Найти"><i className="ti ti-search" aria-hidden="true" /></button>
            <input type="search" name="q" value={draft} onChange={(e) => setDraft(e.target.value)} className="form-control" placeholder={placeholder} aria-label={ariaLabel} />
        </form>
    );
}
