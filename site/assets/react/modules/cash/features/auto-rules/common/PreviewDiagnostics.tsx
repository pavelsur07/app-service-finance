import type { PreviewView } from './autoRules.api';
import { formatDateRu, formatNumber, formatPercent } from './format';
import { ROUTES } from './routes';

export interface PreviewDiagnosticsProps {
    preview: PreviewView;
}

/** «Диагностика условий» (`_rule_diagnostics.html.twig`) — форма и проверка правила. */
export function PreviewDiagnostics({ preview }: PreviewDiagnosticsProps): JSX.Element | null {
    const d = preview.diagnostics;
    // Stage 2: у влияния привязки продавца диагностики нет (`diagnostics: null`).
    if (d === null) {
        return null;
    }
    const ranking = d.ranking;

    return (
        <section className="card mb-3" aria-labelledby="rule-diagnostics-title">
            <div className="card-body">
                <h3 id="rule-diagnostics-title">Диагностика условий</h3>
                {d.contradictions.length > 0 && <p className="text-danger">Несовместимые условия в полях {d.contradictions.join(', ')}.</p>}
                {d.equivalent.length > 0 && (
                    <>
                        <p>Совпадающие определения</p>
                        <ul>
                            {d.equivalent.map((peer) => <li key={peer.id}><a href={ROUTES.check(peer.id)}>{peer.name}</a></li>)}
                        </ul>
                    </>
                )}

                {d.coverage === 'no_eligible' && <p className="text-secondary mb-0">В выбранной выборке нет допустимых операций.</p>}
                {d.coverage === 'no_matches' && <p className="text-secondary mb-0">За период совпадений нет среди {formatNumber(d.eligible)} допустимых операций.</p>}
                {d.coverage === 'matched' && (
                    <>
                        <p>Охват условий в выборке {formatNumber(d.matched)} из {formatNumber(d.eligible)} операций ({formatPercent(d.coverage_percent)}).</p>
                        {d.overlaps.length > 0 && (
                            <details>
                                <summary>Пересечения с другими правилами</summary>
                                <ul className="mt-2">
                                    {d.overlaps.map((overlap) => (
                                        <li key={overlap.rule.id}>
                                            <a href={ROUTES.check(overlap.rule.id)}>{overlap.rule.name}</a>
                                            {' · '}{formatNumber(overlap.count)} из {formatNumber(d.eligible)} ({formatPercent(overlap.percent)})
                                            <ul>
                                                {overlap.examples.map((operation, i) => (
                                                    <li key={`${operation.id}-${i}`}>
                                                        <a href={ROUTES.transaction(operation.id)}>{formatDateRu(operation.occurred_at)} · {operation.description}</a>
                                                    </li>
                                                ))}
                                            </ul>
                                        </li>
                                    ))}
                                </ul>
                            </details>
                        )}
                    </>
                )}

                {ranking !== null && (
                    <details className="mt-3">
                        <summary>Проверка нового порядка выбора — {formatNumber(ranking.count)} операций с отличиями</summary>
                        <p className="text-secondary mt-2">Расчёт для сравнения. Используется действующий порядок выбора.</p>
                        {ranking.reviewed > 0 && (
                            <p>
                                При смене кандидата на статью совпадение с вердиктом финансиста.
                                {' '}{formatNumber(ranking.reviewed_current)} по действующему порядку и
                                {' '}{formatNumber(ranking.reviewed_candidate)} по новому.
                                {' '}Проверено операций {formatNumber(ranking.reviewed)}.
                            </p>
                        )}
                        {ranking.conflict_changed !== null && <p>Состав конфликтов меняется в {formatNumber(ranking.conflict_changed)} операциях.</p>}
                        <ul>
                            {ranking.examples.map((example, i) => (
                                <li key={`${example.id}-${i}`}><a href={ROUTES.transaction(example.id)}>{formatDateRu(example.occurred_at)}</a> · {example.detail}</li>
                            ))}
                        </ul>
                    </details>
                )}
            </div>
        </section>
    );
}
