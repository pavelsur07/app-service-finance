import type { Check } from './documentForm';

const ICONS: Readonly<Record<Check['state'], string>> = { ok: 'ti-circle-check', bad: 'ti-alert-circle', idle: 'ti-circle' };

export interface ChecksCardProps {
    checks: readonly Check[];
    /** Сервер отказал в проведении, и форма с тех пор не менялась. */
    refused: boolean;
}

/** Карточка «Проверка»: чего не хватает для проведения. */
export function ChecksCard({ checks, refused }: ChecksCardProps): JSX.Element {
    const passed = checks.filter((check) => check.state === 'ok').length;
    const [color, text] = refused ? ['bg-yellow-lt', 'Не проведён']
        : passed === checks.length ? ['bg-green-lt', 'Готов к проведению']
            : ['bg-secondary-lt', `Выполнено ${passed} из ${checks.length}`];

    return (
        <section className="card vf-docform-section">
            <div className="card-header"><h2 className="card-title">Проверка</h2><span className={`badge vf-status ms-auto ${color}`}>{text}</span></div>
            <div className="card-body">
                <ul className="vf-bd-checks">
                    {checks.map((check, index) => (
                        <li key={index} className={check.state === 'idle' ? undefined : `is-${check.state}`}>
                            <i className={`ti ${ICONS[check.state]}`} aria-hidden="true" />
                            <span><b>{check.title}</b>{check.hint !== null && <span>{check.hint}</span>}</span>
                        </li>
                    ))}
                </ul>
                <p className="vf-bd-note">Для черновика это не обязательно. Остатки на более поздние даты сервис проверит при проведении.</p>
            </div>
        </section>
    );
}
