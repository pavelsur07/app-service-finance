### Stage 1: JSON API и xlsx воронки — DONE

**Risk:** HIGH-LOCAL · **Stage base commit:** `e6dc4474b2cdfed02f99aca363c36d52374c625a` · **Work items:** 1.1–1.3

- `GET /api/marketplace-funnel`, `GET /api/marketplace-funnel/export`; формулы, запрос и файл не менялись.
- Ошибки — `MarketplaceFunnelExceptionListener`: 422 и 409 `company_changed`.
- Тесты: `FunnelApiTest` (красный — маршрута нет, затем зелёный), 403 — `ModuleAccessTest`.
- Ревью: раунд общий, на handoff (дифф Stage — в основном сгенерированные типы и тесты).
