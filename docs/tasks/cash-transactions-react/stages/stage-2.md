# Stage 2: JSON-действия со строками

## Какую задачу решаем

Действия со строками (удалить, удалить выбранные, принять/отклонить подсказку ИИ, автоправило,
«Создать на основании») отвечают перенаправлением с flash или HTML-фрагментом; у каждого свой
CSRF-токен. Острову нужны JSON-ответы, один токен и одна точка проверки.

## Что будет результатом

| Маршрут | Вход | Ответ |
|---|---|---|
| `DELETE /api/cash/transactions/{id}` | — | 204; повтор по уже удалённой — 204 |
| `POST /api/cash/transactions/bulk-delete` | `{ids: uuid[]}`, 1–200 | `{deleted: n}`; всё или ничего, как сейчас |
| `POST /api/cash/ai-suggestions/{id}/accept` | — | `{outcome: accepted\|stale}` |
| `POST /api/cash/ai-suggestions/{id}/dismiss` | — | 204 |
| `GET /api/cash/transactions/{id}/auto-rule` | — | предпросмотр JSON вместо HTML-фрагмента |
| `POST /api/cash/transactions/{id}/auto-rule` | `{rule_id}` | `{ok, changed?, message?, rule_name?}` — результат `ApplyAutoRuleToTransactionAction` в snake_case |
| `POST /api/cash/transactions/{id}/create-from` | `{confirmed: bool}` | `needs_confirmation`+`warning_message` / `redirect` / `success`+`flash` |

- `CashApiCsrfListener`: POST/PUT/PATCH/DELETE на `/api/cash/*` без верного `X-CSRF-Token` (id `cash_api`)
  → 403 `cash_invalid_csrf`. Контроллеры токен не проверяют.
- Исключения подсказок (`…NotFound` → 404, `…State` → 409) реализуют `CashApiExceptionInterface`.
- После изменения остров перечитывает текущую страницу (`GET /api/cash/transactions`): одна выборка с
  постоянным числом запросов вместо отдельного «прочитать строку» — отклонение от предложения `{item}`,
  проще и даёт верные «Найдено N» и пагинацию.
- Старые HTML-маршруты не трогаем до Stage 4.

## Что считаем выполненной работой

Функциональные тесты на каждый маршрут (успех, отказ, чужая компания, повтор) написаны первыми и
зелёные; тест CSRF обходит все изменяющие маршруты `/api/cash/*` из роутера; регрессия страницы
операций зелёная; PHPStan и CS чистые; `schema.d.ts` обновлён.

## Чек-лист приёмки

- [x] Каждый изменяющий маршрут `/api/cash/*` без токена или с чужим токеном → 403 `cash_invalid_csrf`, данные не меняются.
- [x] Удаление: операция помечена удалённой с автором; повтор — 204; операция перевода — 422 с текстом; чужая — 404.
- [x] Пачка: удаляет все; с переводом внутри — 422, ничего не удалено; 0 или 201 id — 422 `validation_failed`.
- [x] Подсказка: «Принять» ставит статью → `accepted`; повтор → 409; чужая/нет — 404; «Отклонить» → 204.
- [x] Автоправило: предпросмотр отдаёт статус `found|conflict|skipped|none` с данными окна; применение — прежний результат.
- [x] «Создать на основании»: `needs_confirmation` → повтор с `confirmed: true` создаёт документ; чужая — 404.
- [x] Без права `FINANCE_WRITE` — 403 на всех изменяющих.

## Итог

DONE 12.12.2026.

- Тесты: `tests/Functional/Cash/Api/CashTransactionActionsApiTest.php` — 8 сценариев (красные до реализации).
  Тест CSRF обходит маршруты из роутера: 6 изменяющих `/api/cash/*`, без токена и с чужим — 403, данные не меняются.
- Регрессия: `tests/Functional/Cash tests/Unit/Cash` — OK, 828 тестов.
- PHPStan `src/Cash` + тесты — No errors; CS — исправлен `CashAutoRulePreviewResponse`.
- Отклонения: ответ после изменения — без `{item}`, остров перечитывает страницу; удаление теперь пишет автора
  (`deleted_by`) — HTML-маршрут автора не передавал.
- Предпросмотр автоправила покрыт сценариями `found` и `none`; `skipped`/`conflict` — тем же маппингом, что Twig-фрагмент.
- Внутреннее ревью: каждый маршрут — `findOneByIdAndCompanyId` / action с `companyId`; чужое — 404; запись — `FINANCE_WRITE`;
  повтор удаления — 204; транзакцией владеют существующие Action. BLOCKER/IMPORTANT: 0.
