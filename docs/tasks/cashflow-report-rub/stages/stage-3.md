### Stage 3: страница отчёта — DONE

**Risk:** MEDIUM
**Stage base commit:** `d386ae2cd`
**Work items:** 3.1, 3.2, 3.3, 3.4

#### What was done
- Переключатель «В рублях / По валютам» в фильтрах отчёта — только у компании с иностранной валютой;
  выбор держится в скрытом поле формы и в ссылке сброса фильтров.
- Вид «в рублях»: пояснение о курсе, строка «Курсовая разница» перед сальдо на конец, ссылки ячеек
  в «Транзакции ДДС» без фильтра валюты.
- Блок «Остатки по счетам» (валюта счёта, курс ЦБ, рубли, итог) и контроль: расхождение с остатками
  счетов и несошедшиеся переводы — предупреждениями в тексте страницы.
- Причина отката к виду «по валютам» (валюта и дата без курса) — предупреждением над таблицами.

#### Files changed
- `site/templates/report/cashflow.html.twig`, `cashflow/_filters.html.twig`, `cashflow/_table.html.twig`,
  `cashflow/_macros.html.twig` — modified
- `site/templates/report/cashflow/_balances.html.twig` — new
- `site/src/Finance/Controller/ReportCashflowController.php` — modified (`rubRequested` в шаблон)
- `site/tests/Functional/Finance/CashflowReportRubViewTest.php` — new
- `site/tests/Functional/Finance/CashflowReportCurrencyTablesTest.php` — modified (вид «по валютам» задан явно)
- `ARCHITECTURE.md`, `docs/architecture/changelog.md` — modified

#### Definition of Done
- [x] у компании с иностранной валютой есть переключатель, состояние сохраняется в фильтрах и сбросе; у рублёвой компании страница прежняя
- [x] вид «в рублях»: одна таблица, «Курсовая разница» перед сальдо на конец, пояснение о курсе, «Остатки по счетам», предупреждения контроля текстом
- [x] откат по правилу 7 показывает причину (валюта и дата)

#### Checks
- `tests/Functional/Finance` — OK (205 tests, 3007 assertions); после последней правки текста —
  `CashflowReportRubViewTest` и `CashflowReportCurrencyTablesTest` — OK (8 tests, 49 assertions)
- `composer cs:twig` (twigcs) — No violation found; `lint:twig templates/report templates/finance/report` — OK (25 файлов)
- php-cs-fixer и PHPStan по `src/Finance/Controller tests/Functional/Finance` — чисто
- мутации шаблонов, каждая поймана функциональным тестом: ссылка ячейки всегда с валютой; нет строки
  курсовой разницы; выбранный вид теряется при откате
- скриншоты headless-браузером (страницы из функционального теста, стили из `public/build`): вид «в
  рублях», несошедшийся контроль, откат без курса — вёрстка в порядке, предупреждения читаются

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none
- MINOR fixed: при фильтрах Проекты/ЦФО пояснение дополняется тем, что курсовая разница считается по компании
- FOLLOW-UP: ссылка возврата из сверки с дашбордом открывает вид по умолчанию, а не выбранный до сверки

#### External review
- required: no (MEDIUM; шаблоны войдут в раунд на handoff)

#### Risks / reviewer focus
- Курс в блоке счетов печатается как есть, без разделителей разрядов (курсы меньше тысячи).
- Скриншоты сняты со страниц тестового сценария, а не с живой компании.

#### Next
- handoff: полные гейты, итоговое внутреннее ревью в свежей сессии, внешнее ревью всего диффа
