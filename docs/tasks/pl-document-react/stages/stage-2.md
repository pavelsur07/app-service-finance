### Stage 2–3: страницы на React, чистка — DONE

**Risk:** MEDIUM
**Stage base commit:** `1fb737fd7`
**Work items:** 2.1–2.4, 3.1–3.3 (одним коммитом: контроллер страниц один на четыре маршрута, половина удалений держится на второй)

#### What was done
- `modules/finance/features/document`: создание, копия, правка, просмотр; итоги — по правилам регистра, с тестами.
- Общее вынесено в `shared/`: `useLeaveGuard` (ещё и ссылки страницы), `LoadState`; `CategoryField` и `ConfirmDialog` получили заголовок.
- Удалены `DocumentController`, пять шаблонов, `pnl_document.js`, виджет категории для форм, старые e2e.
- HTML-тесты заменены: поведение — `DocumentCardApiTest`, оболочки и доступ — `DocumentPageShellTest`.

#### Checks
- Затронутые PHP-наборы — 386 тестов, 2614 проверок; vitest — 723; lint, typecheck, build — чисто.
- PHPStan — чисто, baseline сократился на 90 строк.
- Браузер (`tests/e2e/pnl-document-island.e2e.cjs`) на 1440, 1280 и 390 px — 29 из 29.

#### Отличия, найденные при проверке
- Ошибка поля исчезает, как только поле исправили.
- На телефоне кнопки просмотра и подвал не вылезают за экран.
