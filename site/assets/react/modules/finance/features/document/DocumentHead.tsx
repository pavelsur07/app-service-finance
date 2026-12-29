import type { ReactNode } from 'react';
import type { Card } from './document.api';
import { ROUTES } from './document.api';

export interface DocumentHeadProps {
    title: string;
    crumb: string;
    /** null — документ ещё не создан: статуса нет. */
    card: Card | null;
    dirty?: boolean;
    actions?: ReactNode;
}

/** Путь, заголовок, статус и действия страницы документа. */
export function DocumentHead({ title, crumb, card, dirty = false, actions }: DocumentHeadProps): JSX.Element {
    return (
        <div className="vf-page-head vf-docform-head">
            <div className="vf-page-head__title">
                <nav aria-label="Путь">
                    <ol className="breadcrumb">
                        <li className="breadcrumb-item">Доходы и расходы</li>
                        <li className="breadcrumb-item"><a href={ROUTES.list}>Документы ОПиУ</a></li>
                        <li className="breadcrumb-item active" aria-current="page">{crumb}</li>
                    </ol>
                </nav>
                <div className="vf-docform-head__line">
                    <h1>{title}</h1>
                    {card !== null && <span className={`badge vf-docform-status vf-docform-status--${card.status.toLowerCase()}`}>{card.statusLabel}</span>}
                    {card?.unmapped === true && <span className="vf-ops-badge-warn" title="Документ создан без полного маппинга категорий ОПиУ">Без маппинга</span>}
                    {dirty && <span className="vf-ops-badge-warn">Есть несохранённые изменения</span>}
                </div>
            </div>
            {actions !== undefined && <div className="btn-list d-print-none">{actions}</div>}
        </div>
    );
}

export const cardTitle = (card: Card): string => `Документ ОПиУ${card.number === null ? '' : ` № ${card.number}`}`;
export const cardCrumb = (card: Card): string => (card.number === null ? 'Документ' : `№ ${card.number}`);
