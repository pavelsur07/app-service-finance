import { useState } from 'react';
import { IndeterminateCheckbox } from '@/react/shared/ui/IndeterminateCheckbox';
import { pluralRu } from '@/react/shared/format/plural';
import { groupBlock, totalsText } from './queue';
import { GroupRows } from './QueueRows';
import type { QueueRowsProps } from './QueueRows';
import type { QueueGroup, QueueSubgroup } from './queue.types';
import styles from './Assignment.module.css';

export interface QueueGroupsProps extends Omit<QueueRowsProps, 'rows'> {
    groups: readonly QueueGroup[];
    /** Группа, строки которой сейчас загружаются для выбора. */
    loadingKey: string | null;
    rowsUrl: (key: string) => string;
    /** Растёт с каждой записью: раскрытые группы перечитывают строки. */
    revision: number;
    onToggleGroup: (part: QueueSubgroup, checked: boolean) => void;
}

/** Контрагент → группы одинаковых назначений платежа. */
export function QueueGroups({ groups, loadingKey, rowsUrl, revision, onToggleGroup, ...rows }: QueueGroupsProps): JSX.Element {
    const [opened, setOpened] = useState<ReadonlySet<string>>(new Set());
    const { selection, canWrite } = rows;
    const inGroup = (key: string): number => [...selection.values()].filter((row) => row.group === key).length;

    return (
        <>
            {groups.map((group) => {
                const title = group.counterparty?.name ?? 'Без контрагента';

                return (
                    <section key={`${group.counterparty?.id ?? ''}${group.direction}${group.currency}`} className={styles.group}>
                        <h2 className={styles.groupHead}>
                            <span>{title}</span>
                            <span className={styles.sub}>{group.count} {pluralRu(group.count, ['операция', 'операции', 'операций'])} · {totalsText([group])}</span>
                        </h2>
                        {group.subgroups.map((part) => {
                            const picked = inGroup(part.key);
                            const block = groupBlock(part, selection.size - picked);
                            const open = opened.has(part.key);
                            const label = part.uniform ? part.sample ?? 'Без назначения платежа' : 'Разные назначения платежа';

                            return (
                                <div key={part.key} className={styles.part}>
                                    <div className={styles.partHead}>
                                        {canWrite && (
                                            <IndeterminateCheckbox
                                                className="form-check-input m-0"
                                                aria-label={`Выбрать группу: ${title}, ${label}`}
                                                title={block ?? undefined}
                                                checked={part.selectable > 0 && picked >= part.selectable}
                                                indeterminate={picked > 0 && picked < part.selectable}
                                                disabled={loadingKey !== null || (block !== null && picked === 0)}
                                                onChange={(event) => onToggleGroup(part, event.target.checked && block === null)}
                                            />
                                        )}
                                        <div className={styles.text}>
                                            <div>{label}</div>
                                            {part.suggestion !== null && <div className={styles.sub}>Предложение: {part.suggestion.category_name}</div>}
                                            {canWrite && block !== null && <div className={styles.sub}>{block}</div>}
                                            <button
                                                type="button"
                                                className="btn btn-link btn-sm p-0"
                                                aria-expanded={open}
                                                onClick={() => setOpened((prev) => {
                                                    const next = new Set(prev);
                                                    if (!next.delete(part.key)) next.add(part.key);

                                                    return next;
                                                })}
                                            >
                                                {open ? 'Скрыть операции' : `Показать операции (${part.count})`}
                                            </button>
                                        </div>
                                        <span className="vf-num text-nowrap">{totalsText([{ ...group, amount: part.amount, count: part.count }])}</span>
                                    </div>
                                    {open && <GroupRows key={revision} {...rows} url={rowsUrl(part.key)} />}
                                </div>
                            );
                        })}
                        {group.subgroups_total > group.subgroups.length && (
                            <div className={styles.note}>Показаны {group.subgroups.length} крупнейших групп из {group.subgroups_total}. Остальные операции — в виде «Операции».</div>
                        )}
                    </section>
                );
            })}
        </>
    );
}
