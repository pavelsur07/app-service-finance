import { useState } from 'react';

/** «Скопировать» рядом с точным основанием документа. */
export function CopyText({ text }: { text: string }): JSX.Element {
    const [copied, setCopied] = useState(false);

    return (
        <button type="button" className="vf-bk-link" aria-label={`Скопировать основание «${text}»`} onClick={() => { navigator.clipboard?.writeText(text).then(() => setCopied(true), () => undefined); }}>
            <span role="status">{copied ? 'Скопировано' : 'Скопировать'}</span>
        </button>
    );
}
