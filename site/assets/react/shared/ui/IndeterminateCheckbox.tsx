import { useEffect, useRef } from 'react';
import type { InputHTMLAttributes } from 'react';

/** Чекбокс «выбрать все» с промежуточным состоянием: `indeterminate` есть только у DOM-свойства. */
export function IndeterminateCheckbox({ indeterminate, ...rest }: InputHTMLAttributes<HTMLInputElement> & { indeterminate: boolean }): JSX.Element {
    const ref = useRef<HTMLInputElement>(null);
    useEffect(() => {
        if (ref.current !== null) {
            ref.current.indeterminate = indeterminate;
        }
    }, [indeterminate]);

    return <input ref={ref} type="checkbox" {...rest} />;
}
