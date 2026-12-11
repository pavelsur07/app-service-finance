### Stage 1: функции тарифов — DONE

**Risk:** HIGH-LOCAL (миграция, доступ)
**Commit:** `f86ac8352`

#### What was done
- `TariffFeature`, колонка `billing_tariffs.features`, `BillingFacadeInterface::hasFeature()`.
- `/admin/billing/tariffs` (старая админка): галочки «функция × тариф», `ROLE_ADMIN` + CSRF.
- Все функции по умолчанию выключены во всех тарифах.

#### Checks
- `AdminTariffFeaturesTest`, `BillingFacadeTest` — зелёные.
- Скриншот страницы снят на стенде.
