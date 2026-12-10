### Stage 1: примеры из решений компании — DONE

**Risk:** MEDIUM
**Stage base commit:** `9c3ad4a7b`
**Work items:** 1.1, 1.2

#### What was done
- `CashCategorizationQuery::findExamplesFor`: в примеры идут решения компании — принятая подсказка ИИ,
  статья после исправления человеком и статья, подтверждённая вердиктом проверки; автоприменение ИИ
  без подтверждения не идёт. У того же контрагента решения человека раньше разнесённых автоправилом.
- `HUMAN_DECISION` — общий SQL-признак «статью поставил человек».

#### Files changed
- `site/src/Cash/Infrastructure/Query/CashCategorizationQuery.php` — modified
- `site/src/Cash/Application/DTO/CashCategorizationExample.php` — modified (комментарий)
- `site/tests/Integration/Cash/Application/CashAiCategorizationTest.php` — modified
- `ARCHITECTURE.md` — modified

#### Definition of Done
- [x] Четыре теста отбора и порядка, красные до правки, зелёные после.
- [x] `ARCHITECTURE.md`: раздел «Cash: ИИ-подсказки статей ДДС», Changelog 2.288.
- [x] Эталонный набор (`findManuallyCategorized`) и ворота автоприменения не тронуты.

#### Checks
- baseline: `phpunit tests/Integration/Cash/Application/CashAiCategorizationTest.php` — OK, 25 тестов.
- targeted: тот же файл — OK, 28 тестов, 110 утверждений.
- module: `phpunit tests/Integration/Cash` — OK, 601 тест, 2681 утверждение.
- `phpstan analyse src/Cash tests/Integration/Cash` — No errors.
- `php-cs-fixer --dry-run` (`.php-cs-fixer.php`) по изменённым файлам — чисто.

#### Internal review
- Итерация 1: BLOCKER 0, IMPORTANT 0. Company scope: подзапросы подсказок и вердиктов — по `:companyId`,
  разбивка — по операции, уже ограниченной компанией. MINOR: устаревший комментарий DTO — исправлен.

#### Замечания
- Прежний тест утверждал, что принятая подсказка в примеры не идёт. Поведение изменено намеренно:
  на проде у трёх новых компаний 25 принятых подсказок — вся их история (`measurements/before.md`).

#### Ревью на handoff
- Внутреннее (свежая сессия): по Stage 1 находок нет.
- Внешнее (Codex), находка 1 IMPORTANT — отклонена: «правка любого поля после автоприменения ИИ делает
  разбивку ручной». `CashTransaction::replaceSplits` переиспользует строку с той же статьёй и сохраняет
  её `source` (тест `CashTransactionSplitSynchronizerTest::testSourceSurvivesAmountOnlyChange`); ручной
  разбивка при автоприменённой статье становится только от действия человека со статьёй (смена и
  возврат, форма разбивки). В docblock `HUMAN_DECISION` добавлена ссылка на это свойство.
