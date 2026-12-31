<?php

declare(strict_types=1);

namespace App\Company\Security;

use App\Billing\Controller\Client\CompanyTariffController;
use App\Billing\Controller\Client\StartCheckoutController;
use App\Company\Controller\Api\CounterpartySearchController;
use App\Company\Controller\CompanyController;
use App\Company\Controller\Consolidation\SaveConsolidationGroupController;
use App\Company\Controller\Counterparty\ApplyCounterpartyDisplayNameController;
use App\Company\Controller\Counterparty\ApplyCounterpartyNormalizeController;
use App\Company\Controller\Counterparty\PreviewCounterpartyNormalizeController;
use App\Company\Controller\Counterparty\ResetCounterpartyDisplayNameController;
use App\Company\Controller\CounterpartyController;
use App\Company\Controller\Deletion\DeleteCompanyController;
use App\Company\Controller\Deletion\RestoreCompanyController;
use App\Company\Controller\FinancialResponsibilityCenterController;
use App\Company\Controller\ProfileController;
use App\Company\Controller\ProjectDirectionController;
use App\MarketplaceEconomics\Controller\Api\SelfBuyoutDeleteController;
use App\MarketplaceEconomics\Controller\Api\SelfBuyoutHintsController;
use App\MarketplaceEconomics\Controller\Api\SelfBuyoutHistoryController;
use App\MarketplaceEconomics\Controller\Api\SelfBuyoutImportPreviewController;
use App\MarketplaceEconomics\Controller\Api\SelfBuyoutListController;
use App\MarketplaceEconomics\Controller\Api\SelfBuyoutListingsController;
use App\MarketplaceEconomics\Controller\Api\SelfBuyoutSalesController;
use App\MarketplaceEconomics\Controller\Api\SelfBuyoutSaveController;
use App\MarketplaceEconomics\Controller\Api\SelfBuyoutTemplateController;
use App\MarketplaceEconomics\Controller\SelfBuyoutsController;
use App\MarketplaceOzon\Controller\OzonPayoutsController;
use App\MarketplaceWb\Controller\WbBalanceController;
use App\ServiceGateway\Controller\Api\Admin\SetCompanyAiAccessController;
use App\Shared\Controller\HomeRedirectController;
use App\Shared\Controller\UiModeController;

/**
 * Карта классов контроллеров → модуль доступа.
 * Точные FQCN проверяются раньше namespace-префиксов.
 *
 * Инвариант вызова: isExempt() проверяется ДО resolve() — exempt-префиксы
 * перекрывают модульные (напр. App\Telegram\Controller\Admin\ внутри App\Telegram\).
 */
final class ModuleAccessMap
{
    /**
     * Точные FQCN → модуль (исключения внутри префиксных зон).
     *
     * @var array<string, Module>
     */
    private const EXACT = [
        // Контрагенты, ЦФО и направления проектов живут в App\Company, но относятся к финансам.
        CounterpartyController::class => Module::FINANCE,
        ApplyCounterpartyDisplayNameController::class => Module::FINANCE,
        ResetCounterpartyDisplayNameController::class => Module::FINANCE,
        PreviewCounterpartyNormalizeController::class => Module::FINANCE,
        ApplyCounterpartyNormalizeController::class => Module::FINANCE,
        FinancialResponsibilityCenterController::class => Module::FINANCE,
        ProjectDirectionController::class => Module::FINANCE,
        // Экран «Выплаты Ozon»; админские экраны MarketplaceOzon — под ROLE_SUPER_ADMIN, без модуля.
        OzonPayoutsController::class => Module::MARKETPLACE,
        WbBalanceController::class => Module::MARKETPLACE,
        // Самовыкупы — внутри экономики SKU, но под своим правом: чувствительные данные.
        SelfBuyoutsController::class => Module::SELF_BUYOUTS,
        SelfBuyoutListController::class => Module::SELF_BUYOUTS,
        SelfBuyoutSaveController::class => Module::SELF_BUYOUTS,
        SelfBuyoutDeleteController::class => Module::SELF_BUYOUTS,
        SelfBuyoutListingsController::class => Module::SELF_BUYOUTS,
        SelfBuyoutSalesController::class => Module::SELF_BUYOUTS,
        SelfBuyoutHintsController::class => Module::SELF_BUYOUTS,
        SelfBuyoutImportPreviewController::class => Module::SELF_BUYOUTS,
        SelfBuyoutHistoryController::class => Module::SELF_BUYOUTS,
        SelfBuyoutTemplateController::class => Module::SELF_BUYOUTS,
    ];

    /**
     * Namespace-префиксы → модуль. Узкий префикс 'App\Cash\Controller\' (а не 'App\Cash\')
     * ограничивает гейт HTTP-слоем Cash; остальные префиксы намеренно покрывают весь модуль.
     *
     * @var array<string, Module>
     */
    private const PREFIXES = [
        'App\\Api\\Controller\\Settings\\' => Module::ADMIN,
        'App\\Cash\\Controller\\' => Module::FINANCE,
        'App\\Finance\\' => Module::FINANCE,
        'App\\Payroll\\' => Module::FINANCE,
        'App\\Settlement\\' => Module::FINANCE,
        'App\\Balance\\' => Module::FINANCE,
        'App\\Budget\\' => Module::FINANCE,
        'App\\Report\\' => Module::FINANCE,
        'App\\Loan\\' => Module::FINANCE,
        'App\\BankSync\\' => Module::FINANCE,
        'App\\Marketplace\\' => Module::MARKETPLACE,
        'App\\MarketplaceAds\\' => Module::MARKETPLACE,
        'App\\MarketplaceAnalytics\\' => Module::MARKETPLACE,
        'App\\MarketplaceEconomics\\' => Module::MARKETPLACE,
        'App\\MarketplaceQuality\\' => Module::MARKETPLACE,
        'App\\MarketplaceFunnel\\' => Module::MARKETPLACE,
        'App\\MarketplacePlProjection\\' => Module::MARKETPLACE,
        'App\\MarketplaceSalesPlan\\' => Module::MARKETPLACE,
        'App\\Inventory\\' => Module::MARKETPLACE,
        'App\\Ingestion\\' => Module::MARKETPLACE,
        'App\\MoySklad\\' => Module::MARKETPLACE,
        'App\\OneC\\Controller\\' => Module::FINANCE, // счета на оплату из 1С; API обработки — PublicAccess по токену
        'App\\Deals\\' => Module::DEALS,
        'App\\Catalog\\' => Module::CATALOG,
        'App\\Company\\Controller\\ProjectDirection\\' => Module::FINANCE,
        'App\\Company\\Controller\\Api\\Counterparty\\' => Module::FINANCE,
        'App\\Company\\Controller\\' => Module::ADMIN,
        'App\\Billing\\' => Module::ADMIN,
        'App\\Telegram\\' => Module::ADMIN,
    ];

    /**
     * Точные FQCN без модульного гейта (личные/общие экраны, не привязанные к модулю).
     *
     * @var list<string>
     */
    private const EXEMPT_EXACT = [
        SetCompanyAiAccessController::class, // spa_admin и ROLE_ADMIN; целевой кабинет задан явно
        \App\Company\Controller\Api\Session\SessionController::class, // Identity/bootstrap, including users without any company.
        \App\Company\Controller\Api\Session\AccessibleCompaniesController::class, // User-scoped discovery, no active company required.
        \App\Company\Controller\Api\Session\SelectActiveCompanyController::class, // Explicit owner/active membership check before session write.
        \App\Shared\Controller\Spa\LogoutController::class, // Symfony logout + token, CSRF and Origin gates; no company required.
        ProfileController::class,   // личный профиль (смена пароля), доступен любому участнику
        UiModeController::class,    // переключение темы UI, личная настройка
        CompanyController::class,   // список/создание/переключение компаний; работает и без активной компании, сам проверяет владельца (переключение — владелец или участник)
        DeleteCompanyController::class,  // удаление компании: работает и без активной компании, владельца сверяет Action
        RestoreCompanyController::class, // восстановление помеченной к удалению компании — она не бывает активной
        SaveConsolidationGroupController::class, // группа консолидации своей компании: владельца и CSRF сверяет сам, активная компания ни при чём
        HomeRedirectController::class, // роутер лендинга «/», доступен любому участнику; сам проверяет права через is_granted
        CompanyTariffController::class, // тариф и оплата активного кабинета (только чтение) — любому участнику; историю оплат видит владелец
        StartCheckoutController::class, // онлайн-оплата тарифа активного кабинета — сам проверяет владельца
        // Общий company-scoped справочник контрагентов: его использует и форма сделки в Deals,
        // и финансовые экраны, поэтому модульный read-гейт подписчика выбрал бы один модуль
        // из двух. Exemption снимает только автоматический гейт: сам контроллер требует
        // finance.read ИЛИ deals.read самостоятельно. Tenant-safe — компания из сессии.
        CounterpartySearchController::class,
    ];

    /**
     * Префиксы без модульного гейта: есть свои гейты (ROLE_ADMIN/ROLE_SUPER_ADMIN)
     * либо общие экраны, которые не должны зависеть от членства в компании.
     *
     * @var list<string>
     */
    private const EXEMPT_PREFIXES = [
        // ApiAccessSubscriber requires the external firewall principal and an explicit endpoint policy.
        'App\\Api\\Controller\\External\\',
        // /internal/* для services/: firewall internal_api (token + IP), ROLE_INTERNAL_SERVICE, без компании.
        'App\\Shared\\Controller\\Internal\\',
        'App\\Marketplace\\Controller\\Internal\\',

        'App\\Admin\\',                          // админка под ROLE_ADMIN
        'App\\OneC\\Controller\\Admin\\',         // /admin/onec/*, ROLE_ADMIN, сырьё любой компании
        'App\\Analytics\\',                      // общий дашборд/health; Stage 5 разделит виджеты
        'App\\Notification\\',                   // общие уведомления дашборда, не привязаны к модулю
        'App\\Telegram\\Controller\\Admin\\',    // /admin/*, гейт ROLE_ADMIN
        'App\\Marketplace\\Controller\\Admin\\', // маппинг-админка под ROLE_ADMIN, без контекста компании
        'App\\Billing\\Controller\\Admin\\',     // /admin/billing/*, ROLE_ADMIN, тариф любого кабинета
        'App\\ServiceGateway\\Controller\\Admin\\', // /admin/services/*, ROLE_ADMIN, сводки сервисов без компаний
        'App\\MarketplaceOzon\\Controller\\Admin\\', // /admin/marketplace/ozon-source-types, ROLE_ADMIN, справочник кодов платформы
        'App\\MarketplaceWb\\Controller\\Admin\\', // /admin/marketplace/wb-source-types, ROLE_ADMIN, справочник кодов платформы
        'App\\MarketplaceAds\\Controller\\Api\\Admin\\', // ROLE_SUPER_ADMIN на классе; mark-failed — свой MARKETPLACE_WRITE
    ];

    public function resolve(string $className): ?Module
    {
        if (isset(self::EXACT[$className])) {
            return self::EXACT[$className];
        }

        $matched = null;
        $matchedLength = 0;
        foreach (self::PREFIXES as $prefix => $module) {
            if (str_starts_with($className, $prefix) && \strlen($prefix) > $matchedLength) {
                $matched = $module;
                $matchedLength = \strlen($prefix);
            }
        }

        return $matched;
    }

    public function isExempt(string $className): bool
    {
        if (\in_array($className, self::EXEMPT_EXACT, true)) {
            return true;
        }

        foreach (self::EXEMPT_PREFIXES as $prefix) {
            if (str_starts_with($className, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
