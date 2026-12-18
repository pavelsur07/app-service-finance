import { useState } from 'react';
import type { Candidates, CandidateEvidence } from '../common/autoRules.api';
import type { PhraseRequest } from '../common/autoRules.api';
import { formatDateRu, formatNumber } from '../common/format';
import { ROUTES } from '../common/routes';

export type CandidateAction =
    | { kind: 'dismiss'; id: string; key: string; search: string | null }
    | { kind: 'phrase'; id: string; request: PhraseRequest };

export interface CandidatesViewProps {
    data: Candidates;
    canWrite: boolean;
    /** Действие в полёте (`id` действия): все кнопки выключены, у нажатой — «…ю…». */
    busy: string | null;
    onAction: (action: CandidateAction) => void;
}

type PhraseGroup = NonNullable<Candidates['phrase']['review']>['checking'][number];

const d = formatDateRu;

/** Экран кандидатов правил (бывший `candidates.html.twig`), только пропсы и черновик выбора цели поиска. */
export function CandidatesView({ data, canWrite, busy, onAction }: CandidatesViewProps): JSX.Element {
    const { strict, verified, phrase, ai } = data;
    const review = phrase.review;
    const dismiss = (key: string, search: string | null = null): JSX.Element => {
        const id = `dismiss:${key}`;

        return (
            <button type="button" className="btn btn-sm btn-outline-secondary" disabled={busy !== null} onClick={() => onAction({ kind: 'dismiss', id, key, search })}>
                {busy === id ? 'Отклоняю…' : 'Отклонить'}
            </button>
        );
    };

    return (
        <>
            <h3>Строгий поиск</h3>
            <div className="alert alert-info" role="status">
                Из кандидата можно подготовить черновик и проверить его на операциях компании.
                Показаны совпадения со статьёй, подтверждённой пользователем в {strict.min_samples} и более операциях минимум
                за {strict.min_distinct_dates} разные даты, с согласованностью 100% за период {d(strict.date_from)}–{d(strict.date_to)}.
            </div>

            <div className="card auto-rule-candidates" data-candidate-count={strict.items.length}>
                <div className="table-responsive">
                    <table className="table card-table table-vcenter">
                        <thead>
                            <tr>
                                <th>Условие</th><th>Значение</th><th>Тип операции</th><th>Предлагаемая статья</th><th>Подтверждения</th><th>Примеры операций</th>
                                <th><span className="visually-hidden">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {strict.items.map((candidate) => (
                                <tr key={candidate.key} className="auto-rule-candidate">
                                    <td>{candidate.field_label}</td>
                                    <td>{candidate.value_label}</td>
                                    <td>{candidate.operation_type_label}</td>
                                    <td>{candidate.category_name}</td>
                                    <td>{candidate.sample_count} операций / {candidate.distinct_date_count} дат</td>
                                    <td>
                                        {candidate.examples.map((example) => (
                                            <a key={example.id} className="operation-example me-1" href={ROUTES.transaction(example.id)}>{d(example.date)}</a>
                                        ))}
                                    </td>
                                    <td>
                                        {canWrite && (
                                            <div className="d-flex flex-wrap gap-2">
                                                <a href={ROUTES.newRule({ candidate: candidate.key })} className="btn btn-sm btn-outline-primary">Подготовить правило</a>
                                                {dismiss(candidate.key)}
                                            </div>
                                        )}
                                    </td>
                                </tr>
                            ))}
                            {strict.items.length === 0 && (
                                <tr><td colSpan={7} className="text-center text-muted py-4">За выбранный период нет кандидатов, соответствующих безопасному порогу.</td></tr>
                            )}
                        </tbody>
                    </table>
                </div>
                {strict.truncated && <div className="card-footer text-muted">Показаны первые {strict.max_candidates} кандидатов.</div>}
            </div>

            <section id="verified-candidates" className="mt-4" aria-labelledby="verified-candidates-heading">
                <h3 id="verified-candidates-heading">Кандидаты с проверкой на отдельном периоде</h3>
                <p className="text-muted">Точность рассчитана по совпавшим операциям с подтверждённой статьёй. Черновики открываются отключёнными.</p>
                {verified.limit !== null ? (
                    <p className="text-muted">Расширенный поиск рассчитан на выборку до {formatNumber(verified.limit)} подтверждённых операций. Доступен строгий поиск выше.</p>
                ) : verified.items.length > 0 ? (
                    <>
                        <div className="row g-3">
                            {verified.items.map((candidate) => (
                                <article key={candidate.key} className="col-12 col-lg-6 verified-candidate">
                                    <div className="card h-100">
                                        <div className="card-body">
                                            <h4 className="mb-1">{candidate.value_label} → {candidate.category_name}</h4>
                                            <p className="text-muted mb-2">{[candidate.evidence?.reason, candidate.operation_type_label].filter(Boolean).join(' · ')}</p>
                                            {candidate.conditions.length > 0 && <ul className="mb-2">{candidate.conditions.map((condition) => <li key={condition}>{condition}</li>)}</ul>}
                                            <p className="mb-2">{candidate.sample_count} операций на {candidate.distinct_date_count} датах в периоде поиска</p>
                                            {candidate.evidence && <Evidence evidence={candidate.evidence} />}
                                            {candidate.examples.length > 0 && (
                                                <details className="mt-2">
                                                    <summary>Примеры из периода поиска</summary>
                                                    {candidate.examples.map((example) => <a key={example.id} href={ROUTES.transaction(example.id)} className="me-2">{d(example.date)}</a>)}
                                                </details>
                                            )}
                                        </div>
                                        {canWrite && (
                                            <div className="card-footer d-flex flex-wrap gap-2">
                                                <a href={ROUTES.newRule({ candidate: candidate.key })} className="btn btn-sm btn-outline-primary">{candidate.draft_label}</a>
                                                {dismiss(candidate.key)}
                                            </div>
                                        )}
                                    </div>
                                </article>
                            ))}
                        </div>
                        {verified.truncated && <p className="text-muted mt-2">Показаны первые {verified.max_candidates} кандидатов.</p>}
                    </>
                ) : (
                    <p className="text-muted">За этот период подходящих кандидатов нет.</p>
                )}
            </section>

            <h3 id="phrase-search" className="mt-4 mb-2">Фразы в назначениях платежей</h3>
            {phrase.refinement && phrase.available && canWrite && (
                <div className="mb-3">
                    <p className="mb-2">Исправления правила «{phrase.refinement.rule_name}», версия {phrase.refinement.revision}</p>
                    <button
                        type="button"
                        className="btn btn-outline-primary"
                        disabled={busy !== null}
                        onClick={() => phrase.refinement && onAction({
                            kind: 'phrase',
                            id: 'phrase:exclusion',
                            request: { target: phrase.refinement.target, purpose: 'exclusion', rule: phrase.refinement.rule_id, revision: phrase.refinement.revision },
                        })}
                    >
                        {busy === 'phrase:exclusion' ? 'Отправляю…' : 'Найти фразу для исключения'}
                    </button>
                </div>
            )}
            {phrase.notice !== null
                ? <p className="text-muted">{phrase.notice}</p>
                : canWrite && <PhraseTargetForm targets={phrase.targets} busy={busy} onAction={onAction} />}
            {phrase.searches.length > 0 && (
                <ul className="list-group mb-3">
                    {phrase.searches.map((search, i) => (
                        <li key={search.task_id ?? `search-${i}`} className="list-group-item">
                            {search.counterparty_name} · {search.category_name} · {search.exclusion && 'Исключение · '}
                            {search.reviewable && search.task_id !== null
                                ? <a href={ROUTES.candidates({ search: search.task_id }, '#phrase-review')}>{search.status_text}</a>
                                : search.status_text}
                        </li>
                    ))}
                </ul>
            )}
            {review && (
                <div id="phrase-review" className="card card-body">
                    <h4>{review.title}</h4>
                    {review.dismissed ? (
                        <p className="text-muted mb-0">Это предложение отклонено.</p>
                    ) : (
                        <>
                            {review.evidence ? <Evidence evidence={review.evidence} /> : <p className="text-muted">Проверка по общей истории подтверждений.</p>}
                            <PhraseMatches groups={review.checking} />
                            {review.prior && (
                                <details id="phrase-history" className="mb-2" open>
                                    <summary>До проверочного периода ({d(review.prior.from)}–{d(review.prior.to)})</summary>
                                    <PhraseMatches groups={review.prior.groups} />
                                </details>
                            )}
                            {review.candidate && canWrite && (
                                <div className="d-flex flex-wrap gap-2">
                                    <a
                                        href={review.candidate.source_rule_id !== null
                                            ? ROUTES.edit(review.candidate.source_rule_id, { exclusion: review.task_id })
                                            : ROUTES.newRule({ candidate: review.task_id })}
                                        className="btn btn-sm btn-outline-primary"
                                    >
                                        {review.candidate.action_label}
                                    </a>
                                    {dismiss(review.candidate.key, review.task_id)}
                                </div>
                            )}
                            {review.blocked_reason !== null && <p className="text-muted mb-0">{review.blocked_reason}</p>}
                        </>
                    )}
                </div>
            )}

            <h3 className="mt-4 mb-2">Предложения ИИ</h3>
            <p className="text-muted mb-2">
                Контрагент, по которому ИИ подсказывал статью, а люди подтвердили её в {ai.min_confirmed} и более операциях без единого отказа.
                Правило создаётся только после проверки и сохранения формы.
            </p>
            <div className="card auto-rule-ai-proposals" data-proposal-count={ai.items.length}>
                <div className="table-responsive">
                    <table className="table card-table table-vcenter">
                        <thead>
                            <tr>
                                <th>Контрагент</th><th>Тип операции</th><th>Статья</th><th>Подтверждено</th><th>Ждут подсказки</th>
                                <th><span className="visually-hidden">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {ai.items.map((proposal) => (
                                <tr key={proposal.key} className="auto-rule-ai-proposal">
                                    <td>{proposal.counterparty_name}</td>
                                    <td>{proposal.direction_label}</td>
                                    <td>{proposal.category_name}</td>
                                    <td>{proposal.confirmed} операций</td>
                                    <td>{proposal.pending}</td>
                                    <td className="text-end">
                                        {canWrite && (
                                            <div className="d-flex flex-wrap justify-content-end gap-2">
                                                <a className="btn btn-sm btn-primary" href={ROUTES.newRule({ fromTransaction: proposal.sample_transaction_id })}>Создать правило</a>
                                                {dismiss(proposal.key)}
                                            </div>
                                        )}
                                    </td>
                                </tr>
                            ))}
                            {ai.items.length === 0 && <tr><td colSpan={6} className="text-center text-muted py-4">Повторяющихся подтверждённых подсказок пока нет.</td></tr>}
                        </tbody>
                    </table>
                </div>
                {ai.truncated && <div className="card-footer text-muted">Показаны первые {ai.items.length} кандидатов.</div>}
            </div>
        </>
    );
}

interface PhraseTargetFormProps {
    targets: Candidates['phrase']['targets'];
    busy: string | null;
    onAction: (action: CandidateAction) => void;
}

/** «Контрагент и статья, подтверждённая финансистом» → «Найти повторяющуюся фразу с ИИ». */
function PhraseTargetForm({ targets, busy, onAction }: PhraseTargetFormProps): JSX.Element {
    const [target, setTarget] = useState(targets[0]?.value ?? '');

    return (
        <form
            className="mb-3"
            onSubmit={(event) => {
                event.preventDefault();
                onAction({ kind: 'phrase', id: 'phrase:target', request: { target } });
            }}
        >
            <label htmlFor="phrase-target" className="form-label">Контрагент и статья, подтверждённая финансистом</label>
            <select id="phrase-target" name="target" className="form-select mb-2" required value={target} onChange={(e) => setTarget(e.target.value)}>
                {targets.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
            </select>
            <div className="d-flex flex-wrap gap-2">
                <button type="submit" className="btn btn-outline-primary" disabled={busy !== null}>
                    {busy === 'phrase:target' ? 'Отправляю…' : 'Найти повторяющуюся фразу с ИИ'}
                </button>
            </div>
        </form>
    );
}

/** `_candidate_evidence.html.twig`: периоды поиска и проверки, точность, контрпримеры. */
function Evidence({ evidence }: { evidence: CandidateEvidence }): JSX.Element {
    return (
        <>
            <div className="small">
                <div>Поиск {d(evidence.training_from)}–{d(evidence.training_to)}</div>
                <div>Проверка {d(evidence.checking_from)}–{d(evidence.checking_to)}</div>
            </div>
            {evidence.matches > 0 ? (
                <>
                    <div className="mt-1">
                        {evidence.correct} из {evidence.matches} с целевой статьёй <strong>({formatNumber(evidence.accuracy ?? 0, 1)}%)</strong>
                    </div>
                    {evidence.counterexamples > 0 && (
                        <details className="mt-1">
                            <summary>Операции с другой статьёй ({evidence.counterexamples})</summary>
                            <ul className="list-unstyled mb-1">
                                {evidence.mistakes_by_category.map((mistake) => <li key={mistake.category}>{mistake.category} · {mistake.count}</li>)}
                            </ul>
                            <ul className="mb-1">
                                {evidence.mistakes.map((example) => <li key={example.id}><a href={ROUTES.transaction(example.id)}>{d(example.date)}</a> · {example.category}</li>)}
                            </ul>
                            {evidence.counterexamples > 1 && <p className="mb-1">Проверьте, поможет ли уточнение условия, отдельное правило или исключение.</p>}
                        </details>
                    )}
                </>
            ) : (
                <p className="text-muted mb-0">В проверочном периоде совпадений среди подтверждённых операций нет.</p>
            )}
        </>
    );
}

/** `_phrase_matches.html.twig`: группы уже отобраны сервером (исключения — только в режиме исключения). */
function PhraseMatches({ groups }: { groups: readonly PhraseGroup[] }): JSX.Element {
    return (
        <>
            {groups.map((group) => (
                <div key={group.group}>
                    <p className="mt-2 mb-1">{group.label} — {group.count}</p>
                    {group.examples.length > 0 && (
                        <ul>
                            {group.examples.map((payment) => (
                                <li key={payment.id}><a href={ROUTES.transaction(payment.id)}>{d(payment.occurred_at)}</a> · {payment.category_name} · {payment.description}</li>
                            ))}
                        </ul>
                    )}
                </div>
            ))}
        </>
    );
}
