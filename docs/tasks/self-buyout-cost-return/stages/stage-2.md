### Stage 2: фронт — DONE

**Risk:** MEDIUM
**Stage base commit:** `7ae1216a6`
**Work items:** 2.1–2.3

#### What was done
- вкладка «Самовыкупы»: три колонки, итог периода; форма, импорт и таблица без «Товар вернулся»
- «По SKU» и Unit Extended: колонки разложения, карточка «Возврат себестоимости»
- таблица отметок: перенос заголовков, прокрутка внутри таблицы (на 390 px страница прокручивалась вбок)

#### Checks
- lint, typecheck, build, Vitest 573, сверка `schema.d.ts` — OK
- Chromium 1440 и 390 px на собранном острове с тестовыми ответами API: только вкладка «Самовыкупы» и форма; «По SKU» и Unit Extended в браузере не проверялись

#### Internal review
- проход по диффу: BLOCKER/IMPORTANT нет; финальное ревью в отдельной сессии — на handoff

#### External review
- required: no на Stage (MEDIUM); раунд — на handoff
