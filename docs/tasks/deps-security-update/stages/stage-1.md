### Stage 1: PHP-пакеты без известных уязвимостей — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `329dcdb8b`
**Work items:** 1.1–1.5

#### What was done
- Обновлены 77 пакетов: Symfony 7.4.28, openspout 4.33.3, predis 3.9.0, Guzzle 7.19.2, Twig 3.32.1 и др.
- Жёсткий пин openspout заменён на `^4.33.3`. Код приложения и конфиги не менялись.
- Doctrine не тронут: DBAL 4.6 объявляет устаревшим `Type::getType()`, его вызывает ORM 3.7.5.

#### Checks
Каждый набор — в своём контейнере со своими Postgres, Redis и `var`.

| Проверка | До (`329dcdb8b`) | После |
|---|---|---|
| `composer audit` | 32 уязвимых пакета | 0 |
| unit | 5591, OK | 5591, OK |
| integration | 3718, 1 ошибка | 3718, OK |
| functional | 2402, OK | 2402, OK |
| PHPStan level 8 | не завершён: 2 ГБ мало для одного процесса | 0 ошибок, baseline не менялся |
| cs, strict types, twigcs | не снимались | OK |
| `lint:container` test и prod | не снимался | OK |

- Ошибка integration до обновления —
  `CashFileDescriptionApplyTest::testDescriptionJobDefersWhileAnotherConnectionOwnsAccountLock`.
  При отдельном повторе файл зелёный на обеих версиях: тест нестабилен.
- Messenger, тела сообщений: 48 классов, закодированных `PhpSerializer`, читаются в
  обе стороны между старой и новой версиями.
- Messenger, Redis-транспорт: новая версия пишет в stream сырой JSON, старая — строку
  `s:N:"…"`. На реальном Redis 7 через `RedisTransport` прочитаны 5 из 5 сообщений в
  каждом направлении, обычных и отложенных. Деплой и откат очередь не ломают.

#### Internal review
- Свежая сессия: BLOCKER 0, IMPORTANT 0, MINOR 1 (не был проверен формат
  Redis-транспорта) — закрыт проверкой выше.
- К сведению: `login_throttling` теперь списывает попытку до проверки пароля и считает
  IPv6 по /64. После деплоя посмотреть на частоту 429 при входе.

#### External review
- Codex, 1 раунд, effort medium, результат `REVIEW_GREEN`. Запущен напрямую: штатный
  скрипт не включает `composer.json` и lock-файл.

#### Не проверено до деплоя
- Реальные `X-Forwarded-*` за Traefik, реальные файлы пользователей, production Redis.
