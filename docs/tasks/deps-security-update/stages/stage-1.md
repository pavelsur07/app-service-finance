### Stage 1: PHP-пакеты без известных уязвимостей — на ревью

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
- 48 классов сообщений Messenger, закодированных `PhpSerializer`, читаются в обе
  стороны между старой и новой версиями: деплой и откат не теряют очередь.

#### Не проверено до деплоя
- Реальные `X-Forwarded-*` за Traefik, реальные файлы пользователей, production Redis.
