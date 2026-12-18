import { Fragment } from 'react';
import { Amount } from '@/react/shared/ui/Amount';
import type { PreviewCell, PreviewView } from './autoRules.api';
import { formatDateRu } from './format';
import { ROUTES } from './routes';

export interface PreviewImpactProps {
    preview: PreviewView;
    /** «за последние шесть месяцев» (форма), «с этим названием в выборке» (продавцы). */
    periodLabel?: string;
    comparisonLabel?: string;
}

/** Число с примерами под `<details>`: до 5 операций, ссылки — в новой вкладке. */
function CountWithExamples({ cell }: { cell: PreviewCell }): JSX.Element {
    if (cell.count === 0) {
        return <>0</>;
    }

    return (
        <details>
            <summary>{cell.count}</summary>
            <ul className="list-unstyled small mt-2">
                {cell.examples.map((example, i) => (
                    <li key={`${example.id}-${i}`} className="mb-1">
                        <a href={ROUTES.transaction(example.id)} target="_blank" rel="noopener">
                            {formatDateRu(example.occurred_at)} · <Amount value={example.amount} /> {example.currency}
                        </a>
                        {example.description && <div>{example.description}</div>}
                        {example.detail !== '' && <div className="text-muted">{example.detail}</div>}
                    </li>
                ))}
            </ul>
        </details>
    );
}

/** «Что изменится после подтверждения» (`_rule_impact.html.twig`) — форма, проверка, продавцы. */
export function PreviewImpact({ preview, periodLabel = 'за выбранный период', comparisonLabel = 'Сравнение действующих правил с предложенной редакцией.' }: PreviewImpactProps): JSX.Element {
    return (
        <div className="card mb-3">
            <div className="card-header"><h3 className="card-title">Что изменится после подтверждения</h3></div>
            <div className="card-body">
                <p>{comparisonLabel} Операций {periodLabel} — {preview.scanned}. Раскройте число, чтобы посмотреть примеры.</p>
                <dl className="row mb-0">
                    {preview.outcomes.map((outcome) => (
                        <Fragment key={outcome.key}>
                            <dt className="col-md-7">{outcome.label}</dt>
                            <dd className="col-md-5"><CountWithExamples cell={outcome} /></dd>
                        </Fragment>
                    ))}
                </dl>
            </div>
            <div className="table-responsive">
                <table className="table mb-0">
                    <caption className="visually-hidden">Различия по полям операции</caption>
                    <thead>
                        <tr>
                            <th>Поле</th>
                            <th>Сменится победившее правило</th>
                            <th>Изменится итоговое значение</th>
                            <th>Появится конфликт</th>
                            <th>Устранится конфликт</th>
                        </tr>
                    </thead>
                    <tbody>
                        {preview.fields.map((row) => (
                            <tr key={row.field}>
                                <th scope="row">{row.label}</th>
                                <td><CountWithExamples cell={row.winner} /></td>
                                <td><CountWithExamples cell={row.value} /></td>
                                <td><CountWithExamples cell={row.conflict_added} /></td>
                                <td><CountWithExamples cell={row.conflict_removed} /></td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
