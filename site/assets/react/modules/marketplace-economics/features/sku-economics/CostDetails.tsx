import { useState } from 'react';
import { Amount } from '@/react/shared/ui/Amount';
import { Modal } from '@/react/shared/ui/Modal';
import type { SkuMetrics } from './sku-economics.types';

interface CostDetailsProps {
    metrics: SkuMetrics;
    name: string;
}

export function CostDetails({ metrics, name }: CostDetailsProps): JSX.Element {
    const [open, setOpen] = useState(false);
    const amount = <Amount value={metrics.total_costs} />;

    if (metrics.cost_details.length === 0) {
        return amount;
    }

    return (
        <>
            <button type="button" className="btn btn-link p-0" aria-haspopup="dialog" aria-label={`Затраты по статьям · ${name} · ${metrics.total_costs} ₽`} onClick={() => setOpen(true)}>
                {amount}<i className="ti ti-list-details ms-1" aria-hidden="true" />
            </button>
            {open && (
                <Modal title="Затраты маркетплейса" scrollable onClose={() => setOpen(false)}>
                    <div className="fw-semibold text-break mb-2">{name}</div>
                    <p className="small text-secondary">Суммы в ₽ с учётом компенсаций. Себестоимость и НДС в затраты МП не входят.</p>
                    <dl className="mb-0">
                        {metrics.cost_details.map((item) => (
                            <div key={item.measure} className="d-flex justify-content-between gap-3 border-bottom py-2">
                                <dt className="fw-normal text-break">{item.label}</dt>
                                <dd className="mb-0"><Amount value={item.amount} /></dd>
                            </div>
                        ))}
                        <div className="d-flex justify-content-between fw-bold pt-3">
                            <dt>Итого</dt>
                            <dd className="mb-0">{amount}</dd>
                        </div>
                    </dl>
                </Modal>
            )}
        </>
    );
}
