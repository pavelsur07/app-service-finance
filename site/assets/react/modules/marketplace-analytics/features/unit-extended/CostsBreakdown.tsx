import React, { useState } from 'react';
import type { CostGroupBreakdown } from './unitExtended.types';
import { formatMoney } from '@/react/shared/format/number';
import cellButton from '@/react/shared/ui/cellButton.module.css';

interface CostsBreakdownProps {
    groups: CostGroupBreakdown[];
    title: string;
    /** Группы сразу раскрыты, суммы с копейками. */
    detailed?: boolean;
}

const CostsBreakdown: React.FC<CostsBreakdownProps> = ({ groups, title, detailed = false }) => {
    const [expandedGroups, setExpandedGroups] = useState<Set<string>>(
        () => new Set(detailed ? groups.map((group) => group.serviceGroup) : []),
    );
    const digits = detailed ? 2 : undefined;

    if (groups.length === 0) {
        return <div className="text-muted small p-2">Нет данных</div>;
    }

    const toggleGroup = (group: string) => {
        setExpandedGroups((prev) => {
            const next = new Set(prev);
            if (next.has(group)) {
                next.delete(group);
            } else {
                next.add(group);
            }
            return next;
        });
    };

    return (
        <div className="p-2">
            <div className="fw-bold small mb-2">{title}</div>
            <table className="table table-sm table-vcenter mb-0">
                <thead>
                    <tr>
                        <th>Группа / Категория</th>
                        <th className="text-end">Начислено</th>
                        <th className="text-end">Сторно</th>
                        <th className="text-end">Нетто</th>
                    </tr>
                </thead>
                <tbody>
                    {groups.map((group) => {
                        const isExpanded = expandedGroups.has(group.serviceGroup);
                        return (
                            <React.Fragment key={group.serviceGroup}>
                                <tr className="fw-semibold">
                                    <td className={cellButton.cell}>
                                        <button
                                            type="button"
                                            className={cellButton.button}
                                            aria-expanded={isExpanded}
                                            onClick={() => toggleGroup(group.serviceGroup)}
                                        >
                                            <i className={`ti ti-chevron-${isExpanded ? 'down' : 'right'} me-1`} aria-hidden="true" />
                                            {group.serviceGroup}
                                        </button>
                                    </td>
                                    <td className="text-end">{formatMoney(group.costsAmount, digits)}</td>
                                    <td className="text-end">{formatMoney(group.stornoAmount, digits)}</td>
                                    <td className="text-end">{formatMoney(group.netAmount, digits)}</td>
                                </tr>
                                {isExpanded && group.categories.map((cat) => (
                                    <tr key={cat.code} className="text-muted">
                                        <td className="ps-4">{cat.name || cat.code}</td>
                                        <td className="text-end">{formatMoney(cat.costsAmount, digits)}</td>
                                        <td className="text-end">{formatMoney(cat.stornoAmount, digits)}</td>
                                        <td className="text-end">{formatMoney(cat.netAmount, digits)}</td>
                                    </tr>
                                ))}
                            </React.Fragment>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
};

export default CostsBreakdown;
