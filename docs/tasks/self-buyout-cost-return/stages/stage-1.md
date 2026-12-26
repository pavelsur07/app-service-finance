### Stage 1: расчёт, API, Excel, «Динамика» — DONE

**Risk:** MEDIUM
**Stage base commit:** `7ae1216a6`
**Work items:** 1.1–1.4

#### What was done
- себестоимость R1, R2, Unit Extended и xlsx разложена на продажи, возвраты покупателей и самовыкупы; итоги и формулы прежние
- список самовыкупов: убранная выручка, себестоимость штуки, возврат, признак «не задана», `totals` за период
- «Товар вернулся» убран из импорта, предпросмотра и шаблона; в API необязателен, в БД остаётся

#### Checks
- новые тесты красные до кода, зелёные после; сверка списка, R1, «Динамики» и Unit Extended — в `SelfBuyoutApiTest` и `SelfBuyoutsTest`
- модули MarketplaceEconomics и MarketplaceAnalytics (Unit, Integration, Functional) — OK

#### Internal review
- проход по диффу: BLOCKER/IMPORTANT нет; финальное ревью в отдельной сессии — на handoff

#### External review
- required: no на Stage (MEDIUM); раунд — на handoff
