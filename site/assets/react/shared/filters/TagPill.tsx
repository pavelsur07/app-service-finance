import { useState } from 'react';
import { ReferencePill } from '../reference-picker';
import { ReferencePanel } from '../reference-picker/ReferencePanel';
import type { PanelProps } from '../reference-picker/ReferencePanel';

interface TagProps {
    label: string;
    items: readonly { id: string; name: string }[];
    selectedIds: readonly string[];
    matchAll: boolean;
    onApply: (ids: string[], matchAll: boolean) => void;
}

export function TagPill({ matchAll, onApply, ...props }: TagProps): JSX.Element {
    return (
        <ReferencePill
            {...props}
            inListOrder
            dialogLabel="Фильтр по тегам"
            renderPanel={(panel) => <TagPanel {...panel} matchAll={matchAll} apply={onApply} />}
        />
    );
}

// При закрытии без применения сбрасываем и галочки, и режим совпадения.
function TagPanel({ matchAll, apply, ...panel }: PanelProps & { matchAll: boolean; apply: TagProps['onApply'] }): JSX.Element {
    const [all, setAll] = useState(matchAll);
    return (
        <ReferencePanel {...panel} onApply={(ids) => { panel.close?.(); apply(ids, all); }}>
            <div className="vf-tag-match border-top p-2" role="radiogroup" aria-label="Совпадение тегов">
                <label className="form-check mb-0">
                    <input className="form-check-input" type="radio" name="tags_mode" checked={!all} onChange={() => setAll(false)} />
                    <span className="form-check-label">Любой из выбранных</span>
                </label>
                <label className="form-check mb-0">
                    <input className="form-check-input" type="radio" name="tags_mode" checked={all} onChange={() => setAll(true)} />
                    <span className="form-check-label">Все выбранные сразу</span>
                </label>
            </div>
        </ReferencePanel>
    );
}
