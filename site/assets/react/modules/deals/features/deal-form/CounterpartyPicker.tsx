import { ListPicker } from '@/react/shared/filters/ListPicker';
import { searchCounterparties } from '@/react/shared/lib/searchCounterparties';
import { usePopover } from '@/react/shared/ui/usePopover';
import type { ReactNode } from 'react';

interface Props {
    party: string;
    id: string;
    locked: boolean;
    newPartyUrl: string;
    error: ReactNode;
    onSelect: (id: string, label: string) => void;
}

export function CounterpartyPicker({ party, id, locked, newPartyUrl, error, onSelect }: Props): JSX.Element {
    const picker = usePopover();
    return (
        <div className="vf-docform-fields__wide">
            <label htmlFor="party" className="form-label">
                Контрагент
            </label>
            <div className="dropdown vf-df-party" ref={picker.rootRef}>
                <button
                    type="button"
                    className={'form-control vf-df-picker' + (party ? '' : ' is-none')}
                    disabled={locked}
                    ref={picker.buttonRef}
                    onClick={picker.toggle}
                    id="party"
                    aria-expanded={picker.open}
                >
                    <span className="vf-df-party__name">{party || 'Без контрагента'}</span>
                    <i className="ti ti-chevron-down ms-auto" />
                </button>
                {picker.open && (
                    <div
                        className="dropdown-menu show vf-ops-pop vf-df-pop"
                        onKeyDown={(e) => {
                            if (e.key === 'Enter' && e.target instanceof HTMLInputElement)
                                e.preventDefault();
                        }}
                        role="dialog"
                        aria-label="Выбор контрагента"
                    >
                        <ListPicker
                            items={[]}
                            selectedId={id}
                            allLabel="Без контрагента"
                            search={{
                                load: searchCounterparties,
                                placeholder: 'Название или ИНН',
                                ariaLabel: 'Название или ИНН',
                                emptyText: 'Не найдено',
                            }}
                            onSelect={(item) => {
                                onSelect(item?.id ?? '', item?.label ?? '');
                                picker.close();
                            }}
                        />
                        <a
                            className="dropdown-item"
                            href={newPartyUrl}
                            target="_blank"
                            rel="noopener"
                        >
                            Новый контрагент ↗
                        </a>
                    </div>
                )}
            </div>
            {error || (
                <div className="form-hint">Можно оставить пустым — например, для розничных продаж.</div>
            )}
        </div>
    );
}
