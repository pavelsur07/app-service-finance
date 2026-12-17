### Stage 1: общий разбор параметров и API — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `fbc802ba0`
**Work items:** 1.1, 1.2, 1.3

#### What was done
- `PlReportPreviewParamsResolver` — единственный разбор адреса отчёта (раньше повторялся в трёх действиях контроллера).
- `PlReportPreviewBuilder` — сетка периодов или сравнение проектов; расчётные классы не менялись.
- `GET /api/finance/pl-report` с OpenAPI-схемой; чужая компания в `company` → 409 `company_changed`.
- Из PHPStan baseline удалены 13 записей.

#### Definition of Done
- [x] API, JSON и XLSX строятся одними классами; компания — только активная
- [x] старые параметры адреса действуют
- [x] расчёт не менялся

#### Checks
- `PlReportPreviewControllerTest`, `PlReportFxDifferenceTest`, `ModuleAccessTest`, `CompanyTaxProfileTest` — OK (50 tests, 373 assertions)

#### External review
- required: no — раунд на handoff, оба Stage в одном диффе
