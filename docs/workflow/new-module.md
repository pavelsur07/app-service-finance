# Новый модуль — конфигурация

## Структура каталогов модуля

```
src/{Module}/Controller/          src/{Module}/Application/          (Action — здесь или в Action/)
src/{Module}/Controller/Api/      src/{Module}/Application/Action/
src/{Module}/Entity/              src/{Module}/Application/Command/  (DTO-команды сценариев)
src/{Module}/Repository/          src/{Module}/Application/DTO/
src/{Module}/Facade/              src/{Module}/Application/Service/
src/{Module}/Enum/                src/{Module}/Domain/
src/{Module}/Form/                src/{Module}/Domain/ValueObject/
src/{Module}/DTO/                 src/{Module}/Domain/Service/
src/{Module}/Message/             src/{Module}/Infrastructure/
src/{Module}/MessageHandler/      src/{Module}/Infrastructure/Api/
src/{Module}/EventListener/       src/{Module}/Infrastructure/Query/
src/{Module}/Exception/           src/{Module}/Infrastructure/Normalizer/
src/{Module}/Command/             (консольные команды)
src/{Module}/Api/Request/         src/{Module}/Api/Response/
tests/Builders/{Module}/
```

Создавать только те каталоги, которые нужны задаче.

```yaml
# config/routes.yaml
newmodule_controllers:
    resource:
        path: ../src/NewModule/Controller/
        namespace: App\NewModule\Controller
    type: attribute

# config/packages/doctrine.yaml
NewModule:
    type: attribute
    is_bundle: false
    dir: '%kernel.project_dir%/src/NewModule/Entity'
    prefix: 'App\NewModule\Entity'
    alias: NewModule

# config/packages/messenger.yaml (если есть async Messages)
App\NewModule\Message\SomeMessage: async_pipeline

# config/packages/twig.yaml (если есть шаблоны)
paths:
    '%kernel.project_dir%/templates/newmodule': NewModule
```

Кроме конфигурации: зона контроллеров модуля в
`site/src/Company/Security/ModuleAccessMap.php`, правило модуля в
`site/tests/Architecture/ModuleBoundaryRules.php`, раздел `## Модуль <Имя>` в
`ARCHITECTURE.md` и строка в `docs/architecture/changelog.md`.

Изменение `messenger.yaml` — HIGH-LOCAL, без STOP (`CLAUDE.md`, «Слои»).

