# Stage 2 — право, журнал, шаблон

Риск: HIGH-LOCAL (доступ, миграция данных системных ролей, публичные эндпоинты).

- `Module::SELF_BUYOUTS` + `ModuleAccess::SELF_BUYOUTS_*` (шаблон атрибута теперь `[a-z_]+`); контроллеры самовыкупов в
  `ModuleAccessMap::EXACT`; write-гейты — `SELF_BUYOUTS_WRITE`. Миграция `Version20261221170000` (обратима):
  «Владелец», «Полный доступ» — write. `CompanyRoleMigrationParityTest` учитывает дописки PATCHES.
- R1/R2/xlsx без права — вид «как в отчёте МП»; вкладка и переключатель скрыты.
- Журнал: `SelfBuyoutAudit` → `audit_log` в транзакции Action; `GET …/history`.
- Шаблон: `GET …/template`.
- `CompanyRoleController`: не присланный модуль — «нет» (старая форма в открытой вкладке браузера не даёт 500). Красный
  до правки: `CompanyRoleControllerTest` 2 падения (форма без `self_buyouts`), зелёный после.

Проверки: `SelfBuyoutApiTest` (7: доступ без права, журнал, шаблон), модуль + Unit/Company + Integration/Company/Security +
Functional/Company + Architecture + Integration/Shared — 901 тест, падает только `ObjectStorageIntegrationTest`
(`var/storage` root — известная проблема окружения, вне задачи). phpstan изменённых — чисто, cs — 0.

Открытый вопрос: недельный xlsx R3 уходит и привязанным в Telegram — в управленческом виде, как раньше; ограничивать ли его
правом — решение Владельца.
