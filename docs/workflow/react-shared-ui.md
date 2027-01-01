# Общие компоненты клиентских экранов site

Компоненты в `site/assets/react/shared/ui` принимают готовые данные и обработчики. Виджет отвечает за запросы, права, маршруты и выбор состояния. В `apps/account` при переносе экрана используйте его дизайн-систему. Общие компоненты site зависят от Tabler и стилей `vf-*`.

## Шапка и действия

```tsx
import { PageHeader } from '@/react/shared/ui/PageHeader';

<PageHeader
    breadcrumbs={['Деньги', <a href={registryHref}>Операции ДДС</a>, 'Разнести']}
    title="Разнести операции"
    lead="Выберите операции и назначьте статью."
>
    {canWrite && <div className="btn-list d-print-none">{actions}</div>}
</PageHeader>
```

Передайте пункты пути по порядку. Последний получает `aria-current="page"`. Заголовок допускает значок статуса. Для длинного пользовательского текста в описании есть `breakLead`. Контейнер действий остаётся прямым потомком шапки. Права и скрытие при печати задаёт экран. У шапок бюджета со специальной раскладкой `budget-head` и у Tabler в автоправилах остаётся своя разметка.

## Состояния списка

```tsx
import { EmptyState, LoadingState } from '@/react/shared/ui/EmptyState';
import { NoticeBar } from '@/react/shared/ui/Notice';

if (error) return <NoticeBar notice={{ variant: 'danger', text: error }} onClose={onClose} />;
if (loading && data === null) return <LoadingState />;
if (data?.total === 0) {
    return (
        <EmptyState title="Записей нет" hint="Измените отбор или сбросьте фильтры.">
            <button type="button" className="btn" onClick={onReset}>Сбросить фильтры</button>
        </EmptyState>
    );
}
```

`LoadingState` озвучивает загрузку. Для нескольких условных пояснений внутри `EmptyState` есть `EmptyHint` из того же файла. Вариант `as="p"` предназначен для короткого текста без заголовка и блочных элементов. Для полноценной обработки запросов со скелетоном, повтором, сбросом и возвратом при 404 используйте `LoadState`. Для сообщений о результате действия есть `NoticeBar`.

## Ошибка поля

```tsx
import { FieldError } from '@/react/shared/ui/FieldError';

<input aria-label="Название" aria-invalid={Boolean(error)} aria-describedby={error ? errorId : undefined} />
{error && <FieldError id={errorId}>{error}</FieldError>}
```

Идентификатор должен быть уникален для поля. Для срочной ошибки можно добавить `role="alert"`. При одновременном показе нескольких ошибок учитывайте озвучивание общей сводки.

## Проверки

`npm run lint` в `site/` проверяет статические `className` в JSX модулей. Он распознаёт литералы и шаблонные строки без подстановок. Динамические классы, корректность условий, права и фокус проверяйте при ревью. Тесты правил находятся в `uiRules.test.ts`. Примеры проверки итоговой разметки через `renderToStaticMarkup` есть в `PageHeader.test.ts` и `feedback.test.ts`.
