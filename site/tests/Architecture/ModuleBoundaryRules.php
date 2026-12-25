<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * Границы модулей как машинная проверка вместо пункта ручного ревью.
 *
 * Правила регистрируются в phpstan.dist.neon с тегом `phpat.test` и исполняются
 * как обычные правила PHPStan, то есть попадают в тот же baseline и тот же гейт.
 */
final class ModuleBoundaryRules
{
    /**
     * Модули, объявившие публичный контракт классом Facade.
     *
     * Критерий — наличие класса, а не каталога: у MoySklad каталог Facade есть,
     * но в нём только .gitkeep, поэтому модуль сюда не входит. Модуль без Facade
     * добавлять нельзя: у нарушения не будет легального способа починки, а гейт,
     * помечающий недостижимое состояние, — дефект (CLAUDE.md, «Health-гейты»).
     */
    private const MODULES_WITH_FACADE = [
        'Balance',
        'Billing',
        'Cash',
        'Catalog',
        'Company',
        'Finance',
        'Ingestion',
        'Inventory',
        'Marketplace',
        'MarketplaceAds',
        'MarketplaceAnalytics',
        'MarketplaceEconomics',
        'MarketplaceOperations',
        'MarketplaceOrders',
        'MarketplaceOzon',
        'MarketplaceRawFacts',
        'MarketplaceWb',
        'Payroll',
        'ServiceGateway',
        'Settlement',
        'Telegram',
    ];

    /**
     * Внутренние слои модуля, закрытые для остальных модулей.
     *
     * Это дословный запрет из CLAUDE.md («Запрещено импортировать Service/,
     * Repository/, Application/, Infrastructure/ чужого модуля»), а не более
     * широкое «снаружи виден только Facade». Разница принципиальна: Facade в
     * этом проекте возвращают Entity и Enum, поэтому запрет на них сделал бы
     * легальное использование Facade невозможным. Ужесточение до
     * Facade+DTO+Enum+Entity — отдельная задача, оно стоит ещё 230 записей.
     */
    private const CLOSED_LAYERS = [
        'Service',
        'Repository',
        'Application',
        'Infrastructure',
    ];

    /**
     * Легаси-зона: CLAUDE.md запрещает создавать здесь новые файлы.
     * Сейчас каталоги пусты (placeholder-.gitignore на 0 байт, то есть сами по
     * себе они ничего не запрещают), а `src/Service` не существует вовсе.
     *
     * Проверяется именно существование класса (`shouldNot()->exist()`), а не
     * зависимость от него: иначе созданный, но пока никем не используемый
     * легаси-класс проходил бы гейт и всплывал позже.
     *
     * Остаточные пробелы, названные честно: PHPat сравнивает namespace класса,
     * а не путь файла, поэтому правило опирается на PSR-4 (`App\` -> `src/`).
     * Файл в `src/Controller/` с намеренно другим namespace, равно как и файл
     * вообще без class/interface/trait/enum, проверку пройдёт. Закрыть это
     * можно только файловым гейтом — отдельная проверка, не задача PHPat.
     */
    private const LEGACY_NAMESPACES = [
        'App\Entity',
        'App\Service',
        'App\Repository',
        'App\Controller',
    ];

    /**
     * Публичная часть слоя Application: типы, которыми Facade описывает свой
     * контракт. `CompanyFacade`-семейство возвращает
     * `App\Company\Application\DTO\FinancialResponsibilityCenterDTO`,
     * `CashFacade` принимает `App\Cash\Application\DTO\*Input`. Закрыть их
     * вместе с остальным Application значило бы запретить типизированное
     * использование самого Facade — то самое недостижимое состояние.
     */
    private const OPEN_APPLICATION_SUBLAYER = 'Application\DTO';

    /**
     * Код конкретного маркетплейса внутри Marketplace: провайдер — граница
     * первого уровня, слои (`Application`, `Domain`, `Infrastructure`…) — внутри
     * него. Ключ — короткое имя для identifier правила.
     */
    private const MARKETPLACE_PROVIDER_NAMESPACES = [
        'Ozon' => 'App\Marketplace\Ozon',
        'Wildberries' => 'App\Marketplace\Wildberries',
    ];

    /**
     * @return iterable<string, Rule>
     */
    public function test_module_internals_are_closed_to_other_modules(): iterable
    {
        foreach (self::MODULES_WITH_FACADE as $module) {
            $closed = [];
            foreach (self::CLOSED_LAYERS as $layer) {
                $closed[] = Selector::inNamespace(sprintf('App\%s\%s', $module, $layer));
            }

            yield $module => PHPat::rule()
                ->classes(Selector::AllOf(
                    Selector::inNamespace('App'),
                    // Тесты сознательно вне правила: интеграционному тесту
                    // положено дотягиваться до внутренностей проверяемого модуля.
                    Selector::Not(Selector::inNamespace('App\Tests')),
                    Selector::Not(Selector::inNamespace(sprintf('App\%s', $module))),
                ))
                ->shouldNot()
                ->dependOn()
                ->classes(Selector::AnyOf(...$closed))
                ->excluding(Selector::inNamespace(sprintf(
                    'App\%s\%s',
                    $module,
                    self::OPEN_APPLICATION_SUBLAYER,
                )))
                ->because(sprintf(
                    'внутренние слои модуля %s закрыты: снаружи доступны App\%s\Facade '
                    .'и типы его контракта App\%s\Application\DTO',
                    $module,
                    $module,
                    $module,
                ));
        }
    }

    /**
     * Код провайдеров Marketplace закрыт для остальных модулей целиком.
     *
     * Правило выше закрывает только слои модуля (`App\Marketplace\Application`
     * и т. д.), а код Ozon и WB переезжает в `App\Marketplace\{Ozon,Wildberries}\…`
     * — под него это правило не попадает. Без отдельного запрета, например,
     * `Ozon\Domain\OzonCostCategory` снова стал бы доступен Analytics напрямую,
     * хотя такие обращения только что переведены на фасады
     * (`docs/tasks/marketplace-provider-facades/`).
     *
     * Исключения для `Application\DTO` здесь нет намеренно: типы контракта
     * фасадов живут в общем `App\Marketplace\Application\DTO`, а не у провайдера.
     *
     * На момент добавления оба пространства пусты — гейт зелёный с первого дня
     * и включается сам, как только туда переезжают файлы. Граница та же, что у
     * остальных правил: PHPat видит настоящую связь классов, голый `use` —
     * нет.
     */
    public function test_marketplace_provider_code_is_closed_to_other_modules(): Rule
    {
        $providers = [];
        foreach (self::MARKETPLACE_PROVIDER_NAMESPACES as $namespace) {
            $providers[] = Selector::inNamespace($namespace);
        }

        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace('App'),
                Selector::Not(Selector::inNamespace('App\Tests')),
                Selector::Not(Selector::inNamespace('App\Marketplace')),
            ))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::AnyOf(...$providers))
            ->because(
                'код провайдеров Marketplace закрыт: снаружи доступны App\Marketplace\Facade '
                .'и типы его контракта App\Marketplace\Application\DTO',
            );
    }

    /**
     * Провайдеры Marketplace не зависят друг от друга.
     *
     * Разделение по провайдеру имеет смысл, пока Ozon и WB меняются независимо;
     * общее для обоих живёт в `App\Marketplace\*` вне провайдерских пространств.
     * При анализе модуля (сентябрь 2026) прямых связей Ozon ↔ WB было ноль, и
     * правило удерживает это состояние.
     *
     * @return iterable<string, Rule>
     */
    public function test_marketplace_providers_do_not_depend_on_each_other(): iterable
    {
        foreach (self::MARKETPLACE_PROVIDER_NAMESPACES as $provider => $namespace) {
            $others = [];
            foreach (self::MARKETPLACE_PROVIDER_NAMESPACES as $otherProvider => $otherNamespace) {
                if ($otherProvider !== $provider) {
                    $others[] = Selector::inNamespace($otherNamespace);
                }
            }

            yield $provider => PHPat::rule()
                ->classes(Selector::inNamespace($namespace))
                ->shouldNot()
                ->dependOn()
                ->classes(Selector::AnyOf(...$others))
                ->because(sprintf(
                    'код провайдера %s не зависит от других провайдеров: общее — в App\Marketplace вне провайдеров',
                    $provider,
                ));
        }
    }

    /**
     * Ingestion не создаёт операций ОПиУ.
     *
     * Запрет на весь namespace `App\Finance`, а не точечно по классам ОПиУ:
     * вызов фасада — это тоже импорт `App\Finance\Facade\*`, поэтому одно
     * правило закрывает оба пути, прямой и через посредника. Слой `Facade`
     * правилом выше не закрыт, и без этого `FinanceFacade::createPLDocument()`
     * из Ingestion прошёл бы гейт.
     *
     * Ingestion — загрузка и нормализация сырья; наружу он отдаёт данные, а не
     * операции ОПиУ. Их создаёт Marketplace при закрытии месяца по маппингу
     * «категория затрат → категория ОПиУ», привязанному к компании. Второй
     * источник тех же операций дал бы двойной учёт или расхождение, и молча.
     *
     * Проекция ОПиУ из Ingestion была отключена PR #2302 (06.08.2026); правило
     * превращает то решение из договорённости в проверяемый гейт. На момент
     * добавления в Ingestion ноль импортов `App\Finance`, то есть гейт зелёный
     * с первого дня (`docs/workflow/health-gates.md`).
     *
     * Граница правила, названная честно: PHPat видит настоящую связь классов —
     * тип свойства или параметра, создание, статический вызов. Один лишь
     * `use App\Finance\...;` без использования гейт не роняет (проверено), как
     * и обращение через строку с полным именем класса, контейнер или рефлексию.
     * Правило закрывает обычный путь, а не злонамеренный обход.
     */
    public function test_ingestion_does_not_create_pnl_operations(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Ingestion'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('App\Finance'))
            ->because(
                'Ingestion не создаёт операций ОПиУ — ни напрямую, ни через фасады. '
                .'Их создаёт Marketplace при закрытии месяца.',
            );
    }

    /**
     * Cash не зависит от Analytics: дашборд узнаёт об изменениях ДДС из
     * события `App\Cash\Domain\Event\CashTransactionsChanged`.
     *
     * До этапа 6 плана Cash (`docs/tasks/cash-architecture/plan.md`) семь Action'ов Cash
     * вызывали `SnapshotCacheInvalidator` напрямую, а Analytics читал данные
     * Cash — модули зависели друг от друга по кругу. Теперь подписчик живёт в
     * Analytics (`InvalidateSnapshotOnCashChangeListener`), и обратная ссылка
     * запрещена. Направление Analytics → Cash правилом не закрывается.
     *
     * На момент добавления в `src/Cash/` ноль ссылок на `App\Analytics`.
     */
    public function test_cash_does_not_depend_on_analytics(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Cash'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('App\Analytics'))
            ->because(
                'Cash сообщает об изменениях событием CashTransactionsChanged, '
                .'Analytics подписывается сам — иначе модули снова зависят по кругу.',
            );
    }

    /**
     * Банковская интеграция вынесена из Cash в BankSync (Stage 1 `docs/tasks/bank-sync`):
     * BankSync загружает выписку через `CashFacade`, а Cash о банках не знает. Обратная
     * ссылка вернула бы круговую зависимость и протокол банка в ДДС.
     *
     * На момент добавления в `src/Cash/` ноль ссылок на `App\BankSync`.
     */
    public function test_cash_does_not_depend_on_bank_sync(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Cash'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('App\BankSync'))
            ->because('Cash принимает выписку контрактом CashFacade; банки и их протоколы — в BankSync.');
    }

    /**
     * Обратное направление: Finance не потребляет сообщения и события Ingestion.
     *
     * Правило выше закрывает путь «Ingestion зовёт Finance», но исторически
     * связь была обратной: `Finance\EventSubscriber\NormalizationCompletedSubscriber`
     * слушал событие Ingestion и создавал по нему операции ОПиУ, а надгробия
     * `Mark/RebuildPnlPeriodMessage` реализовывали `App\Ingestion\Message\CompanyAwareMessage`.
     * Всё это удалено, но без запрета подписчик можно завести заново, и первое
     * правило осталось бы зелёным — двойной учёт вернулся бы молча.
     *
     * Запрет намеренно узкий — только `Message` и `Domain\Event`, то есть
     * механизм «Ingestion дёргает пересчёт ОПиУ». Чтение данных Ingestion из
     * Finance иным способом правилом не закрывается: такой задачи не ставилось.
     *
     * На момент добавления в `src/Finance/` ноль ссылок на `App\Ingestion`,
     * то есть гейт зелёный с первого дня.
     */
    public function test_finance_does_not_consume_ingestion_messages(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Finance'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\Ingestion\Message'),
                Selector::inNamespace('App\Ingestion\Domain\Event'),
            )
            ->because(
                'Пересчёт ОПиУ не запускается из Ingestion: подписка Finance на его '
                .'сообщения и события возвращала бы удалённую проекцию.',
            );
    }

    /**
     * `MarketplaceRawFacts` — приём фактов из сервисов, первый модуль нового контура
     * (`docs/tasks/marketplace-profit-pipeline/DATA.md` §4, §6). Он не знает каналов и учёта:
     * ресурс для него — непрозрачная строка, запись источника не разбирается. Единственная
     * внешняя зависимость — шлюз `ServiceGateway` (фасад, типы контракта, исключения).
     *
     * Запрет перечисляет модули, знание которых превратило бы приём в ещё один `Ingestion`:
     * легаси маркетплейсов и учёт. На момент добавления ссылок нет — гейт зелёный с первого дня.
     */
    public function test_marketplace_raw_facts_knows_neither_channels_nor_accounting(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\MarketplaceRawFacts'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\Marketplace'),
                Selector::inNamespace('App\MarketplaceAds'),
                Selector::inNamespace('App\MarketplaceAnalytics'),
                Selector::inNamespace('App\Ingestion'),
                Selector::inNamespace('App\Inventory'),
                Selector::inNamespace('App\Finance'),
                Selector::inNamespace('App\Cash'),
            )
            ->because(
                'MarketplaceRawFacts хранит записи источника как есть: разбор — в переводчике канала, '
                .'компанию по подключению определяет фасад ServiceGateway.',
            );
    }

    /**
     * `MarketplaceOperations` — канон нового контура (`docs/tasks/marketplace-profit-pipeline/DATA.md`
     * §4–§6, §9): ниже канона от канала остаётся только строка `channel`. Модуль не знает
     * переводчиков каналов, легаси маркетплейсов, приём фактов и учёт — их знание сделало бы
     * канон ещё одним `Marketplace`. Запись мимо фасада закрывает список MODULES_WITH_FACADE.
     * На момент добавления ссылок нет — гейт зелёный с первого дня.
     */
    public function test_marketplace_operations_knows_no_channels(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\MarketplaceOperations'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\MarketplaceOzon'),
                Selector::inNamespace('App\MarketplaceEconomics'),
                Selector::inNamespace('App\MarketplaceWb'),
                Selector::inNamespace('App\Marketplace'),
                Selector::inNamespace('App\MarketplaceAds'),
                Selector::inNamespace('App\MarketplaceAnalytics'),
                Selector::inNamespace('App\Ingestion'),
                Selector::inNamespace('App\MarketplaceRawFacts'),
                Selector::inNamespace('App\Finance'),
                Selector::inNamespace('App\Cash'),
            )
            ->because(
                'канон одинаков для всех каналов: правила Ozon и WB — в переводчиках, '
                .'статьи ОПиУ — в проекции, исходные записи — в MarketplaceRawFacts.',
            );
    }

    /**
     * `MarketplaceOzon` — переводчик Ozon нового контура (`DATA.md` §4, §6): факты читает через фасад
     * `MarketplaceRawFacts`, пишет только через фасад канона, листинги — через фасад `Marketplace`, ИИ — через
     * фасад `ServiceGateway`. Легаси
     * маркетплейсов (`Ingestion`, `MarketplaceAds`, внутренности `Marketplace`), WB и учёт ему
     * недоступны: иначе переводчик снова срастается со старым разбором.
     */
    public function test_marketplace_ozon_uses_only_facades(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\MarketplaceOzon'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\Marketplace'),
                Selector::inNamespace('App\MarketplaceWb'),
                Selector::inNamespace('App\MarketplaceAds'),
                Selector::inNamespace('App\MarketplaceAnalytics'),
                Selector::inNamespace('App\Ingestion'),
                Selector::inNamespace('App\Inventory'),
                Selector::inNamespace('App\Finance'),
                Selector::inNamespace('App\Cash'),
            )
            ->excluding(Selector::inNamespace('App\Marketplace\Facade'))
            ->because(
                'переводчик Ozon знает только фасады: факты — MarketplaceRawFacts, канон — MarketplaceOperations, '
                .'листинги — Marketplace\\Facade; разбор легаси и учёт ему не нужны.',
            );
    }

    public function test_marketplace_sales_plan_reads_only_facades(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\MarketplaceSalesPlan'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\Marketplace'),
                Selector::inNamespace('App\MarketplaceOzon'),
                Selector::inNamespace('App\MarketplaceWb'),
                Selector::inNamespace('App\MarketplaceOperations'),
                Selector::inNamespace('App\MarketplaceEconomics'),
                Selector::inNamespace('App\MarketplaceRawFacts'),
                Selector::inNamespace('App\MarketplaceFunnel'),
                Selector::inNamespace('App\MarketplaceOrders'),
                Selector::inNamespace('App\MarketplaceAds'),
                Selector::inNamespace('App\MarketplaceAnalytics'),
                Selector::inNamespace('App\Ingestion'),
                Selector::inNamespace('App\Finance'),
                Selector::inNamespace('App\Cash'),
            )
            ->excluding(
                Selector::inNamespace('App\Marketplace\Facade'),
                Selector::inNamespace('App\Marketplace\DTO'),
                Selector::inNamespace('App\MarketplaceOrders\Facade'),
                Selector::inNamespace('App\MarketplaceOrders\Application\DTO'),
            )
            ->because('план продаж читает листинги, теги и себестоимость только через Marketplace\\Facade, а факт продаж — только через фасад модуля заказов; легаси и деньги не трогает.');
    }

    public function test_marketplace_orders_reads_raw_facts_only(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\MarketplaceOrders'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\Marketplace'),
                Selector::inNamespace('App\MarketplaceOzon'),
                Selector::inNamespace('App\MarketplaceWb'),
                Selector::inNamespace('App\MarketplaceOperations'),
                Selector::inNamespace('App\MarketplaceEconomics'),
                Selector::inNamespace('App\MarketplaceFunnel'),
                Selector::inNamespace('App\MarketplaceSalesPlan'),
                Selector::inNamespace('App\MarketplaceAds'),
                Selector::inNamespace('App\MarketplaceAnalytics'),
                Selector::inNamespace('App\Ingestion'),
                Selector::inNamespace('App\Finance'),
                Selector::inNamespace('App\Cash'),
            )
            ->because('заказы и продажи по дню заказа берутся только из фактов MarketplaceRawFacts; канон денег, легаси-заказы Ingestion и потребители (план продаж) — не источник.');
    }

    /**
     * `MarketplaceFunnel` — таблица воронки продаж: факты берёт только из фасада `MarketplaceRawFacts`;
     * переводчики денег, канон, легаси и учёт ему недоступны.
     */
    public function test_marketplace_funnel_stays_out_of_money_and_legacy(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\MarketplaceFunnel'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\Marketplace'),
                Selector::inNamespace('App\MarketplaceOzon'),
                Selector::inNamespace('App\MarketplaceWb'),
                Selector::inNamespace('App\MarketplaceOperations'),
                Selector::inNamespace('App\MarketplaceAds'),
                Selector::inNamespace('App\MarketplaceAnalytics'),
                Selector::inNamespace('App\Ingestion'),
                Selector::inNamespace('App\Finance'),
                Selector::inNamespace('App\Cash'),
            )
            ->excluding(Selector::inNamespace('App\Marketplace\Facade'))
            ->because('воронка — не деньги: в экономику и ОПиУ она не подмешивается, факты приходят из MarketplaceRawFacts, названия товаров — из Marketplace\\Facade.');
    }

    /**
     * `MarketplaceWb` — переводчик WB нового контура (этап 8.3): как `MarketplaceOzon` — только фасады
     * `MarketplaceRawFacts`, канона и `Marketplace`; переводчик Ozon, легаси WB и учёт ему недоступны.
     */
    public function test_marketplace_wb_uses_only_facades(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\MarketplaceWb'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\Marketplace'),
                Selector::inNamespace('App\MarketplaceOzon'),
                Selector::inNamespace('App\MarketplaceAds'),
                Selector::inNamespace('App\MarketplaceAnalytics'),
                Selector::inNamespace('App\Ingestion'),
                Selector::inNamespace('App\Inventory'),
                Selector::inNamespace('App\Finance'),
                Selector::inNamespace('App\Cash'),
            )
            ->excluding(Selector::inNamespace('App\Marketplace\Facade'))
            ->because(
                'переводчик WB знает только фасады: факты — MarketplaceRawFacts, канон — MarketplaceOperations, '
                .'листинги — Marketplace\\Facade; переводчик Ozon и разбор легаси WB ему не нужны.',
            );
    }

    /**
     * `MarketplaceEconomics` — витрина экономики SKU (`DATA.md` §4, §6): канон читает через фасад
     * `MarketplaceOperations`, себестоимость и листинги — через фасад `Marketplace`, рекламу (временно,
     * до этапа 6) — через фасад `MarketplaceAds`, остатки — через фасад `Inventory`. Правила каналов
     * (переводчики), исходные факты и учёт ей недоступны: экономика считается только из канона.
     */
    public function test_marketplace_economics_reads_canon_only(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\MarketplaceEconomics'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\MarketplaceOzon'),
                Selector::inNamespace('App\MarketplaceWb'),
                Selector::inNamespace('App\MarketplaceRawFacts'),
                Selector::inNamespace('App\Marketplace'),
                Selector::inNamespace('App\MarketplaceAds'),
                Selector::inNamespace('App\MarketplaceAnalytics'),
                Selector::inNamespace('App\Ingestion'),
                Selector::inNamespace('App\Inventory'),
                Selector::inNamespace('App\Finance'),
                Selector::inNamespace('App\Cash'),
            )
            ->excluding(
                Selector::inNamespace('App\Marketplace\Facade'),
                Selector::inNamespace('App\Marketplace\Enum'),
                Selector::inNamespace('App\MarketplaceAds\Facade'),
                Selector::inNamespace('App\Inventory\Facade'),
                Selector::inNamespace('App\Inventory\Application\DTO'),
            )
            ->because(
                'экономика считается из канона: операции — MarketplaceOperations, себестоимость — Marketplace\\Facade, '
                .'реклама — MarketplaceAds\\Facade (до этапа 6), остатки — Inventory\\Facade; переводчики и факты ей не нужны.',
            );
    }

    /**
     * `MarketplaceQuality` — экран R10 (`stages/stage-7.md` §7.3): сводит звенья нового контура и только
     * читает их фасады; подписи кабинетов — `Marketplace\Facade`. Внутренности модулей контура и легаси ему недоступны.
     */
    public function test_marketplace_quality_reads_facades_only(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\MarketplaceQuality'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\MarketplaceRawFacts'),
                Selector::inNamespace('App\MarketplaceOzon'),
                Selector::inNamespace('App\MarketplaceWb'),
                Selector::inNamespace('App\MarketplaceOperations'),
                Selector::inNamespace('App\MarketplaceEconomics'),
                Selector::inNamespace('App\Marketplace'),
                Selector::inNamespace('App\MarketplaceAds'),
                Selector::inNamespace('App\MarketplaceAnalytics'),
                Selector::inNamespace('App\Ingestion'),
                Selector::inNamespace('App\Finance'),
                Selector::inNamespace('App\Cash'),
            )
            ->excluding(
                Selector::inNamespace('App\MarketplaceRawFacts\Facade'),
                Selector::inNamespace('App\MarketplaceRawFacts\Application\DTO'),
                Selector::inNamespace('App\MarketplaceOzon\Facade'),
                Selector::inNamespace('App\MarketplaceOzon\Application\DTO'),
                Selector::inNamespace('App\MarketplaceWb\Facade'),
                Selector::inNamespace('App\MarketplaceWb\Application\DTO'),
                Selector::inNamespace('App\MarketplaceOperations\Facade'),
                Selector::inNamespace('App\MarketplaceOperations\Application\DTO'),
                Selector::inNamespace('App\MarketplaceEconomics\Facade'),
                Selector::inNamespace('App\MarketplaceEconomics\Application\DTO'),
                Selector::inNamespace('App\Marketplace\Facade'),
            )
            ->because('экран качества только сводит звенья контура: каждое читается через свой фасад; подписи кабинетов — Marketplace\\Facade.');
    }

    /**
     * `MarketplacePlProjection` — ОПиУ маркетплейсов из канона (`docs/tasks/marketplace-pl-projection`):
     * статьи читает через фасад `Finance`, виды — из `MarketplaceOperations`. В ОПиУ не пишет.
     */
    public function test_marketplace_pl_projection_reads_facades_only(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\MarketplacePlProjection'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\MarketplaceRawFacts'),
                Selector::inNamespace('App\MarketplaceOzon'),
                Selector::inNamespace('App\MarketplaceWb'),
                Selector::inNamespace('App\MarketplaceEconomics'),
                Selector::inNamespace('App\MarketplaceQuality'),
                Selector::inNamespace('App\Marketplace'),
                Selector::inNamespace('App\MarketplaceAds'),
                Selector::inNamespace('App\MarketplaceAnalytics'),
                Selector::inNamespace('App\Ingestion'),
                Selector::inNamespace('App\Finance'),
                Selector::inNamespace('App\Cash'),
            )
            ->excluding(
                Selector::inNamespace('App\Finance\Facade'),
                Selector::inNamespace('App\Finance\DTO'),
                Selector::inNamespace('App\Finance\Application\DTO'),
                Selector::inNamespace('App\Finance\Enum'),
                Selector::inNamespace('App\Marketplace\Facade'),
                Selector::inNamespace('App\MarketplaceEconomics\Facade'),
                Selector::inNamespace('App\MarketplaceEconomics\Application\DTO'),
            )
            ->because('проекция ОПиУ считается из канона и правил компании; статьи — через фасад Finance, текущий расчёт для сравнения — через фасад Marketplace, себестоимость — через фасад MarketplaceEconomics.');
    }

    /** Канон, переводчики и экономика SKU о маппинге на ОПиУ не знают (`DATA.md` §9.3). */
    public function test_pipeline_does_not_know_pl_projection(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::inNamespace('App\MarketplaceRawFacts'),
                Selector::inNamespace('App\MarketplaceOperations'),
                Selector::inNamespace('App\MarketplaceOzon'),
                Selector::inNamespace('App\MarketplaceWb'),
                Selector::inNamespace('App\MarketplaceEconomics'),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('App\MarketplacePlProjection'))
            ->because('маппинг на ОПиУ — забота только MarketplacePlProjection.');
    }

    public function test_legacy_zone_stays_empty(): Rule
    {
        $legacy = [];
        foreach (self::LEGACY_NAMESPACES as $namespace) {
            $legacy[] = Selector::inNamespace($namespace);
        }

        return PHPat::rule()
            ->classes(Selector::AnyOf(...$legacy))
            ->shouldNot()
            ->exist()
            ->because('легаси-зона заморожена: новый код живёт в src/{Module}');
    }
}
