### Stage 1: расчёт начислений без записи в журнал — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `7027112557f5aa4b571724049bb73df3b80ff979`

- `FinanceFacade::accrualDocuments()`: знак регистра, участие в прибыли по формулам дерева компании, причины непригодности.
- `AccrualPosting`: выбор счёта, свёртка строк, исключение себестоимости и справочных статей.
- Отличие от плана: сверка состава прибыли сделана по каждой статье обоих шаблонов, а не по сумме месяца.
- Для Stage 3: `ACC_ADVANCES_RECEIVED` тоже нужен отрицательный остаток, иначе выручка до оплаты остановится с ошибкой.

Checks: Unit Balance и Finance, Integration Balance и Finance — 709 тестов, 2777 проверок, OK. PHPStan и CS изменённых файлов — OK.
Internal review: 1 проход в той же сессии, открытых BLOCKER и IMPORTANT нет; ревью в новой сессии — на handoff. External: не требуется.
