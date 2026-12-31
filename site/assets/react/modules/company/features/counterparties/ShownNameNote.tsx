import { ROUTES } from './counterparties.api';
import type { CounterpartyRow } from './counterparties.types';

/** Пояснение: в списках показывается не наименование из формы. О ручном — всегда: смена наименования его не меняет. */
export function ShownNameNote({ card, canWrite }: { card: CounterpartyRow; canWrite: boolean }): JSX.Element | null {
    if (!card.manualName && card.shownName === card.name) {
        return null;
    }

    return (
        <div className="alert alert-info mb-3" role="note">
            {/* Плашка — flex: без обёртки текст распался бы на колонки. */}
            <div>
                В списках и при выборе отображается как <strong>{card.shownName}</strong> ({card.manualName ? 'задано вручную' : 'по правилам'}).{' '}
                {canWrite && !card.manualName && 'После изменения наименования оно сбросится — показываться будет новое наименование, пока его не приведут кнопкой «Применить» в списке или нормализацией.'}
                {canWrite && card.manualName && 'Изменение наименования его не поменяет. '}
                {canWrite && card.manualName && (card.archived
                    ? 'Чтобы вернуть исходное, сначала верните контрагента из архива.'
                    : <>Вернуть исходное можно в <a href={ROUTES.find(card.inn ?? card.name)}>списке контрагентов</a>.</>)}
            </div>
        </div>
    );
}
