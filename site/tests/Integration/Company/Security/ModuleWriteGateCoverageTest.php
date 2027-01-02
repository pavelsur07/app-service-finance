<?php

declare(strict_types=1);

namespace App\Tests\Integration\Company\Security;

use App\Company\Security\Module;
use App\Company\Security\ModuleAccessMap;
use App\Company\Security\PublicAccess;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Каждый мутирующий маршрут в модулях с расставленными write-гейтами обязан быть закрыт,
 * причём гейтом именно своего модуля.
 *
 * Инвариант держит расстановку Stage 3–4 от тихой эрозии. Устройство выбрано так, чтобы
 * не иметь fail-open путей:
 *
 * - обход идёт по скомпилированной RouteCollection, а не по атрибутам методов: у invokable
 *   контроллеров `#[Route]` висит на классе, и проверка «по методу» их бы пропускала;
 * - покрытие определяется через ModuleAccessMap, а не вторым списком неймспейсов, который
 *   разъехался бы с картой. Неклассифицированный контроллер — падение, а не пропуск;
 * - exempt-зоны и делегированные owner-проверки не пропускаются по классу: каждый такой
 *   мутирующий маршрут перечислен в ROUTE_POLICY поимённо с указанием, чем именно он закрыт.
 *   Новый мутирующий маршрут в exempt-классе роняет тест, пока его не классифицируют;
 * - ROUTE_POLICY проверяется и на устаревание: запись про исчезнувший маршрут тоже падение;
 * - `#[PublicAccess]` признаётся явным осознанным исключением: это машинно-проверяемый атрибут,
 *   а не догадка;
 * - гейтом признаётся только точный атрибут `module.<resolved>.write`, точная форма
 *   `denyAccessUnlessGranted(ModuleAccess::<MODULE>_WRITE)` в теле (для смешанных GET+POST,
 *   тело читается по токенам без комментариев и строк) либо запись в ROUTE_POLICY
 *   с совпадающим `Class::method`. Эвристик вида «где-то упомянут assertOwner» нет;
 * - маршрут без явного `methods` считается мутирующим без исключений: read-страницы обязаны
 *   объявлять `methods: ['GET']`, тогда read-only держит сам роутер, а не список в тесте;
 * - счётчики ведутся по каждому модулю, поэтому потеря целой группы не спрячется за общим порогом.
 */
final class ModuleWriteGateCoverageTest extends KernelTestCase
{
    /**
     * Мутирующие маршруты, закрытые не модульным write-гейтом. Каждая запись называет и политику,
     * и ожидаемый `Class::method`, поэтому переназначение имени маршрута на другой контроллер
     * не даёт безусловного пропуска — запись перестанет совпадать и тест упадёт.
     *
     * `owner`             — в теле экшена `assertOwner($company)`: сверка владельца именно активной компании.
     * `delegated-owner`   — экшен тонкий, владельца сверяет Action (DisableCompanyMemberAction и др.).
     * `inline-owner`      — сверка владельца сравнением `$company->getUser()` прямо в теле.
     * `authenticated-self`— личная настройка пользователя, компания не при чём.
     * `firewall`          — доступ ограничен access_control в security.yaml (админка, `/internal/*`).
     * `balance-*`         — свежий FINANCE_WRITE + конкретное право BalanceAccess;
     *                       `balance-disabled` — старый endpoint всегда отвечает 410.
     *                       Точный actor-вызов дополнительно проверяется по PHP-токенам.
     *
     * Негативное поведение этих маршрутов покрыто функционально: CompanyRoleControllerTest
     * (`testNonOwnerCannotAccessRoles`), CompanyMemberAccessRoleTest, CompanyMemberAccessTest.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const ROUTE_POLICY = [
        // SPA session-only mutations: Symfony token + Origin/CSRF; company selection
        // additionally checks owner/active membership. Covered by SpaAuthenticationTest
        // and SelectActiveCompanyTest; never grants a module write permission.
        'spa_account_logout' => ['authenticated-self', 'App\Shared\Controller\Spa\LogoutController::__invoke'],
        'spa_admin_logout' => ['authenticated-self', 'App\Shared\Controller\Spa\LogoutController::__invoke'],
        'spa_account_select_company' => ['authenticated-self', 'App\Company\Controller\Api\Session\SelectActiveCompanyController::__invoke'],
        // BalanceAccess reads fresh FINANCE rights and applies company-scoped grants.
        // Every route remains individually bound to its controller and exact actor gate.
        // Negative behavior: ModuleMixedRouteGateTest, BalanceLedgerUiTest and
        // LedgerReadAndPeriodTest (revocation, delegated rights, owner-only mutation).
        'api_balance_accounts_create' => ['balance-manage', 'App\Balance\Controller\Api\Account\CreateBalanceAccountController::__invoke'],
        'api_balance_accounts_update' => ['balance-manage', 'App\Balance\Controller\Api\Account\UpdateBalanceAccountController::__invoke'],
        'api_balance_accounts_archive' => ['balance-manage', 'App\Balance\Controller\Api\Account\ArchiveBalanceAccountController::__invoke'],
        'api_balance_accounts_restore' => ['balance-manage', 'App\Balance\Controller\Api\Account\RestoreBalanceAccountController::__invoke'],
        'api_balance_accounts_delete' => ['balance-manage', 'App\Balance\Controller\Api\Account\DeleteBalanceAccountController::__invoke'],
        'api_balance_accounts_rebuild' => ['balance-manage', 'App\Balance\Controller\Api\Account\RebuildBalanceAccountsController::__invoke'],
        'api_balance_accruals_automation' => ['balance-manage', 'App\Balance\Controller\Api\Accrual\SetBalanceAccrualAutomationController::__invoke'],
        'api_balance_accruals_transfer' => ['balance-manage', 'App\Balance\Controller\Api\Accrual\TransferBalanceAccrualsController::__invoke'],
        'api_balance_cash_assign' => ['balance-manage', 'App\Balance\Controller\Api\Cash\AssignBalanceCashAccountController::__invoke'],
        'api_balance_cash_automation' => ['balance-manage', 'App\Balance\Controller\Api\Cash\SetBalanceCashAutomationController::__invoke'],
        'api_balance_cash_preset_apply' => ['balance-manage', 'App\Balance\Controller\Api\Cash\ApplyBalanceCashPresetController::__invoke'],
        'api_balance_cash_preset_preview' => ['balance-manage', 'App\Balance\Controller\Api\Cash\PreviewBalanceCashPresetController::__invoke'],
        'api_balance_cash_preset_undo' => ['balance-manage', 'App\Balance\Controller\Api\Cash\UndoBalanceCashPresetController::__invoke'],
        'api_balance_cash_rules_save' => ['balance-manage', 'App\Balance\Controller\Api\Cash\SaveBalanceCashRulesController::__invoke'],
        'api_balance_cash_transfer' => ['balance-manage', 'App\Balance\Controller\Api\Cash\TransferBalanceCashController::__invoke'],
        'api_balance_documents_create' => ['balance-prepare', 'App\Balance\Controller\Api\Document\CreateBalanceDocumentController::__invoke'],
        'api_balance_documents_update' => ['balance-prepare', 'App\Balance\Controller\Api\Document\UpdateBalanceDocumentController::__invoke'],
        'api_balance_documents_delete' => ['balance-prepare', 'App\Balance\Controller\Api\Document\DeleteBalanceDocumentController::__invoke'],
        'api_balance_documents_post' => ['balance-post', 'App\Balance\Controller\Api\Document\PostBalanceDocumentController::__invoke'],
        'api_balance_documents_reverse' => ['balance-post', 'App\Balance\Controller\Api\Document\ReverseBalanceDocumentController::__invoke'],
        'api_balance_articles_create' => ['balance-manage', 'App\Balance\Controller\Api\Article\SaveArticleController::__invoke'],
        'api_balance_articles_edit' => ['balance-manage', 'App\Balance\Controller\Api\Article\SaveArticleController::__invoke'],
        'api_balance_sync_retry' => ['balance-manage', 'App\Balance\Controller\Api\Sync\RetrySyncController::__invoke'],
        'balance_structure_move' => ['balance-manage', 'App\Balance\Controller\BalanceCategoryMoveController::__invoke'],
        'api_balance_articles_delete' => ['balance-manage', 'App\Balance\Controller\Api\Article\DeleteArticleController::__invoke'],
        'balance_structure_archive' => ['balance-manage', 'App\Balance\Controller\BalanceCategoryMutationController::__invoke'],
        'api_balance_access_save' => ['balance-manage', 'App\Balance\Controller\Api\Access\SaveAccessController::__invoke'],
        'balance_structure_link_money_accounts_total' => ['balance-disabled', 'App\Balance\Controller\BalanceLegacyLinkController::__invoke'],
        'balance_structure_link_money_funds_total' => ['balance-disabled', 'App\Balance\Controller\BalanceLegacyLinkController::__invoke'],
        'api_balance_periods_close' => ['balance-periods', 'App\Balance\Controller\Api\Period\ChangePeriodController::__invoke'],
        'api_balance_periods_reopen' => ['balance-periods', 'App\Balance\Controller\Api\Period\ChangePeriodController::__invoke'],
        'api_balance_setup_save' => ['balance-manage', 'App\Balance\Controller\Api\Setup\SaveSetupController::__invoke'],
        'api_balance_setup_seed' => ['balance-manage', 'App\Balance\Controller\Api\Setup\SeedController::__invoke'],
        'api_balance_account_target_save' => ['balance-prepare', 'App\Balance\Controller\Api\Account\SaveTargetController::__invoke'],

        // Онлайн-оплата тарифа: только владелец кабинета (OnlinePaymentTest — участнику 403).
        'company_price_checkout' => ['owner', 'App\Billing\Controller\Client\StartCheckoutController::__invoke'],
        'settings_api_permissions' => ['owner', 'App\Api\Controller\Settings\PermissionsController::__invoke'],
        'settings_api_create' => ['owner', 'App\Api\Controller\Settings\CreateController::__invoke'],
        'settings_api_rename' => ['owner', 'App\Api\Controller\Settings\RenameController::__invoke'],
        'settings_api_revoke' => ['owner', 'App\Api\Controller\Settings\RevokeController::__invoke'],
        'settings_api_check' => ['owner', 'App\Api\Controller\Settings\CheckController::__invoke'],

        // Шаблоны ролей и участники: owner-only, проверка в теле экшена.
        'company_role_new' => ['owner', 'App\Company\Controller\CompanyRoleController::new'],
        'company_role_create' => ['owner', 'App\Company\Controller\CompanyRoleController::new'],
        'company_role_edit' => ['owner', 'App\Company\Controller\CompanyRoleController::edit'],
        'company_role_update' => ['owner', 'App\Company\Controller\CompanyRoleController::edit'],
        'company_role_delete' => ['owner', 'App\Company\Controller\CompanyRoleController::delete'],
        'company_users_invite' => ['owner', 'App\Company\Controller\CompanyMemberController::invite'],
        'company_invite_revoke' => ['owner', 'App\Company\Controller\CompanyMemberController::revokeInvite'],
        'company_member_access_role' => ['owner', 'App\Company\Controller\CompanyMemberController::setAccessRole'],
        'settings_report_api_key_generate' => ['owner', 'App\Company\Controller\ReportApiKeyController::generate'],
        'settings_report_api_key_revoke' => ['owner', 'App\Company\Controller\ReportApiKeyController::revoke'],
        // Тонкие экшены: владельца сверяет Action.
        'company_member_disable' => ['delegated-owner', 'App\Company\Controller\CompanyMemberController::disableMember'],
        'company_member_enable' => ['delegated-owner', 'App\Company\Controller\CompanyMemberController::enableMember'],
        'company_member_disable_legacy' => ['delegated-owner', 'App\Company\Controller\CompanyMemberController::legacyDisable'],
        'company_member_enable_legacy' => ['delegated-owner', 'App\Company\Controller\CompanyMemberController::legacyEnable'],
        'company_users_invite_legacy' => ['delegated-owner', 'App\Company\Controller\CompanyMemberController::legacyInvite'],
        'company_invite_revoke_legacy' => ['delegated-owner', 'App\Company\Controller\CompanyMemberController::legacyRevoke'],
        'company_member_access_role_legacy' => ['delegated-owner', 'App\Company\Controller\CompanyMemberController::legacySetAccessRole'],
        // Компании: сверка владельца инлайном, работает и без активной компании.
        'company_new' => ['inline-owner', 'App\Company\Controller\CompanyController::new'],
        'company_edit' => ['inline-owner', 'App\Company\Controller\CompanyController::edit'],
        'company_delete' => ['delegated-owner', 'App\Company\Controller\Deletion\DeleteCompanyController::__invoke'],
        'company_restore' => ['delegated-owner', 'App\Company\Controller\Deletion\RestoreCompanyController::__invoke'],
        'company_set_active' => ['inline-owner', 'App\Company\Controller\CompanyController::setActive'],
        'company_tax_profile_save' => ['inline-owner', 'App\Company\Controller\TaxProfile\SaveCompanyTaxProfileController::__invoke'],
        'company_tax_profile_delete' => ['inline-owner', 'App\Company\Controller\TaxProfile\DeleteCompanyTaxProfileController::__invoke'],
        'company_consolidation_save' => ['inline-owner', 'App\Company\Controller\Consolidation\SaveConsolidationGroupController::__invoke'],
        // Личные настройки пользователя.
        'app_profile_password' => ['authenticated-self', 'App\Company\Controller\ProfileController::changePassword'],
        'app_ui_mode_switch' => ['authenticated-self', 'App\Shared\Controller\UiModeController::__invoke'],
        // Мутации SPA-админки: spa_admin и ROLE_ADMIN, назначение роли — ROLE_SUPER_ADMIN.
        'spa_admin_account_change' => ['firewall', 'App\\Admin\\Controller\\Api\\Accounts\\ChangeAccountController::__invoke'],
        'spa_admin_users_role' => ['firewall', 'App\\Admin\\Controller\\Api\\Users\\UpdateUserRoleController::__invoke'],
        'spa_admin_users_create' => ['firewall', 'App\\Admin\\Controller\\Api\\Users\\CreateUserAccountController::__invoke'],
        'spa_admin_company_ai_access' => ['firewall', 'App\\ServiceGateway\\Controller\\Api\\Admin\\SetCompanyAiAccessController::__invoke'],
        // Админка: отдельный firewall и access_control.
        'admin_auth_login' => ['firewall', 'App\Admin\Controller\Security\AdminAuthController::login'],
        'admin_company_modules' => ['firewall', 'App\Admin\Controller\CompanyModulesController::__invoke'],
        'admin_user_create_account' => ['firewall', 'App\Admin\Controller\CreateAccountController::__invoke'],
        'admin_user_update_roles' => ['firewall', 'App\Admin\Controller\UserController::updateRoles'],
        'admin_telegram_bot_new' => ['firewall', 'App\Telegram\Controller\Admin\TelegramBotController::new'],
        'admin_telegram_bot_edit' => ['firewall', 'App\Telegram\Controller\Admin\TelegramBotController::edit'],
        'admin_telegram_bot_toggle' => ['firewall', 'App\Telegram\Controller\Admin\TelegramBotController::toggle'],
        'admin_telegram_bot_webhook_set' => ['firewall', 'App\Telegram\Controller\Admin\TelegramBotController::webhookSet'],
        'admin_billing_company_assign' => ['firewall', 'App\Billing\Controller\Admin\AssignCompanyTariffController::__invoke'],
        'admin_ai_company_access' => ['firewall', 'App\ServiceGateway\Controller\Admin\AiCompanyAccessController::__invoke'],
        'admin_ai_company_limits' => ['firewall', 'App\ServiceGateway\Controller\Admin\AiCompanyLimitsController::__invoke'],
        // firewall internal_api (Bearer INTERNAL_AUTH_TOKEN + IP-allowlist, ROLE_INTERNAL_SERVICE):
        // квота WB finance для wb-fetcher, данных компаний не меняет (контракт wb-finance-quota v1).
        'internal_wb_finance_sales_reports_slot' => ['firewall', 'App\Marketplace\Controller\Internal\WbFinanceSalesReportsSlotController::__invoke'],
        'internal_wb_finance_sales_reports_rate_limited' => ['firewall', 'App\Marketplace\Controller\Internal\WbFinanceSalesReportsRateLimitedController::__invoke'],
        'admin_billing_company_payment' => ['firewall', 'App\Billing\Controller\Admin\RegisterCompanyPaymentController::__invoke'],
        'admin_billing_tariffs_save' => ['firewall', 'App\Billing\Controller\Admin\SaveTariffFeaturesController::__invoke'],
        'admin_billing_company_cancel_next' => ['firewall', 'App\Billing\Controller\Admin\CancelScheduledTariffController::__invoke'],
        'admin_ingestion_external_categories_confirm_ozon_type' => ['firewall', 'App\Admin\Controller\IngestionExternalCategoriesController::confirmOzonType'],
        'admin_marketplace_ozon_source_types_confirm' => ['firewall', 'App\MarketplaceOzon\Controller\Admin\ConfirmOzonSourceTypeController::__invoke'],
        'admin_marketplace_wb_source_types_confirm' => ['firewall', 'App\MarketplaceWb\Controller\Admin\ConfirmWbSourceTypeController::__invoke'],
        'admin_ingestion_external_categories_discover' => ['firewall', 'App\Admin\Controller\IngestionExternalCategoriesController::discover'],
        'admin_ingestion_external_categories_import_ozon_details' => ['firewall', 'App\Admin\Controller\IngestionExternalCategoriesController::importOzonDetails'],
        'admin_ingestion_external_categories_refresh_ozon_metadata' => ['firewall', 'App\Admin\Controller\IngestionExternalCategoriesController::refreshOzonMetadata'],
        'admin_ingestion_external_categories_resolve_ozon_type_group_dispute' => ['firewall', 'App\Admin\Controller\IngestionExternalCategoriesController::resolveOzonTypeGroupDispute'],
        'admin_ingestion_external_categories_seed_defaults' => ['firewall', 'App\Admin\Controller\IngestionExternalCategoriesController::seedDefaults'],
        'admin_ingestion_external_categories_update_mapping' => ['firewall', 'App\Admin\Controller\IngestionExternalCategoriesController::updateMapping'],
        'admin_marketplace_mapping_error_resolve' => ['firewall', 'App\Marketplace\Controller\Admin\MappingErrorResolveController::__invoke'],
        'marketplace_ads_admin_mark_load_job_failed' => ['firewall', 'App\MarketplaceAds\Controller\Api\Admin\MarkAdLoadJobFailedController::__invoke'],
    ];

    /** Минимум мутирующих маршрутов на модуль — против «тихого» зануления обхода. */
    private const MIN_MUTATING_PER_MODULE = [
        'finance' => 40,
        'marketplace' => 50,
        'deals' => 5,
        'catalog' => 3,
        // В admin модульный write-гейт остался только у telegram-интеграции: остальные мутации
        // группы закрыты строже и перечислены в ROUTE_POLICY.
        'admin' => 1,
        // запись, удаление и разбор файла отметок самовыкупа
        'self_buyouts' => 3,
    ];

    private const MUTATING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * Гейты строже модульного. Сравниваются точно: `ROLE_ADMIN` не должен совпадать
     * с гипотетическим `ROLE_ADMIN_SOMETHING`.
     *
     * `ROLE_COMPANY_OWNER` сюда НЕ входит: это глобальная роль из role_hierarchy, её ставит
     * CreateCompanyOwnerAccountAction при регистрации. Она означает «пользователь зарегистрирован
     * как владелец компании», а не «владелец активной компании», поэтому владелец компании A,
     * будучи read-only участником компании B, прошёл бы такой гейт и записал бы в компанию B.
     * Заменой tenant-scoped write-гейту она быть не может — только дополнением.
     */
    private const STRICTER_ATTRIBUTES = ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'];

    public function testEveryMutatingRouteInCoveredModulesIsGatedByItsOwnModule(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);
        $map = new ModuleAccessMap();

        $problems = [];
        // мутации закрыты у всех модулей: новый модуль без порога в MIN_MUTATING_PER_MODULE — падение ниже
        $perModule = array_fill_keys(array_map(static fn (Module $module): string => $module->value, Module::cases()), 0);
        $mutatingByClass = [];
        $readByClass = [];
        $usedRoutePolicies = [];

        foreach ($router->getRouteCollection() as $routeName => $route) {
            $controller = (string) ($route->getDefaults()['_controller'] ?? '');
            if ('' === $controller) {
                continue;
            }

            [$className, $methodName] = $this->splitController($controller);

            if (!str_starts_with($controller, 'App\\') || !class_exists($className)) {
                // Не наш контроллер или неразрешимый callable. Read-маршруты фреймворка
                // игнорируем, но мутирующий неразрешимый маршрут прятать нельзя.
                if ($this->isMutatingRoute($route) && str_starts_with($controller, 'App\\')) {
                    $problems[] = sprintf('%s (%s) — контроллер не разрешается в класс', $routeName, $controller);
                }

                continue;
            }

            $isMutating = $this->isMutatingRoute($route);
            $exempt = $map->isExempt($className);
            $module = $map->resolve($className);

            // Read-маршруты интересны только как контекст для проверки class-level write-гейта.
            if (!$isMutating) {
                if (!$exempt && null !== $module) {
                    $readByClass[$className][] = $routeName;
                }

                continue;
            }

            // Явное осознанное исключение: логин, регистрация, приём инвайта, вебхуки.
            if ($this->hasPublicAccess($className, $methodName)) {
                continue;
            }

            if (isset(self::ROUTE_POLICY[$routeName])) {
                [$policy, $expectedController] = self::ROUTE_POLICY[$routeName];
                $actualController = $className.'::'.$methodName;
                if ($expectedController !== $actualController) {
                    $problems[] = sprintf(
                        '%s — политика %s выписана на %s, а маршрут ведёт на %s',
                        $routeName,
                        $policy,
                        $expectedController,
                        $actualController,
                    );
                }

                if (str_starts_with($policy, 'balance-') && !$this->hasBalancePolicyGate($className, $methodName, $policy)) {
                    $problems[] = sprintf('%s — отсутствует точный BalanceAccess-гейт политики %s', $routeName, $policy);
                }

                $usedRoutePolicies[$routeName] = $policy;

                continue;
            }

            if ($exempt) {
                $problems[] = sprintf('%s (%s::%s) — мутирующий маршрут в exempt-зоне без записи в ROUTE_POLICY', $routeName, $className, $methodName);

                continue;
            }

            if (null === $module) {
                // Заявленное правило: неклассифицированный контроллер — падение, а не пропуск.
                // Иначе перенос контроллера в нераспознанный namespace снимает с него надзор.
                $problems[] = sprintf('%s (%s::%s) — не классифицирован в ModuleAccessMap', $routeName, $className, $methodName);

                continue;
            }

            $mutatingByClass[$className][] = $routeName;
            ++$perModule[$module->value];

            // Пустой список методов означает «принимает всё», то есть и GET, и POST:
            // такой маршрут одновременно читающий и мутирующий, атрибут отрезал бы чтение.
            $routeMethods = $route->getMethods();
            $acceptsRead = [] === $routeMethods || [] !== array_intersect($routeMethods, ['GET', 'HEAD']);

            if ($acceptsRead) {
                // Смешанный GET+POST: атрибут закрыл бы и чтение, поэтому гейт обязан быть
                // рантайм-проверкой в теле. Поведение подтверждает ModuleMixedRouteGateTest.
                if ($this->hasWriteAttribute($className, $methodName)) {
                    $problems[] = sprintf('%s (%s::%s) — write-атрибут на смешанном GET+POST маршруте отрежет чтение', $routeName, $className, $methodName);

                    continue;
                }

                if (!$this->hasInlineGate($className, $methodName, $module)) {
                    $problems[] = sprintf('%s (%s::%s) — нет рантайм-гейта %s', $routeName, $className, $methodName, $this->writeConstant($module));
                }

                continue;
            }

            if (!$this->isGated($className, $methodName, $module)) {
                $problems[] = sprintf(
                    '%s (%s::%s) — нет гейта %s',
                    $routeName,
                    $className,
                    $methodName,
                    $this->writeConstant($module),
                );
            }
        }

        // Class-level write-гейт на классе, у которого есть и read-маршруты, отрезал бы чтение.
        foreach (array_keys($mutatingByClass) as $className) {
            if (!isset($readByClass[$className])) {
                continue;
            }
            if ($this->hasClassLevelWriteGate($className)) {
                $problems[] = sprintf('%s — class-level write-гейт отрезает read-маршруты %s', $className, implode(', ', $readByClass[$className]));
            }
        }

        // Устаревшая запись в карте политик так же опасна, как отсутствующая: она бы молча
        // разрешала маршрут, которого уже нет, и маскировала переименование.
        $stale = array_diff(array_keys(self::ROUTE_POLICY), array_keys($usedRoutePolicies));
        self::assertSame([], array_values($stale), 'ROUTE_POLICY описывает маршруты, которых больше нет: '.implode(', ', $stale));

        self::assertEqualsCanonicalizing(array_keys($perModule), array_keys(self::MIN_MUTATING_PER_MODULE), 'у каждого модуля — порог мутирующих маршрутов');
        foreach (self::MIN_MUTATING_PER_MODULE as $moduleValue => $minimum) {
            self::assertGreaterThanOrEqual(
                $minimum,
                $perModule[$moduleValue],
                sprintf('Модуль %s: найдено %d мутирующих маршрутов, ожидалось не меньше %d — проверьте обход RouteCollection.', $moduleValue, $perModule[$moduleValue], $minimum),
            );
        }

        self::assertSame([], $problems, "Мутирующие маршруты без корректного write-гейта:\n".implode("\n", $problems));
    }

    public function testAccountWritesRequireFinanceWrite(): void
    {
        foreach (['Create', 'Update', 'Close', 'Reopen'] as $action) {
            self::assertTrue($this->hasClassLevelWriteGate('App\\Cash\\Controller\\Api\\Accounts\\'.$action.'MoneyAccountController'));
        }
    }

    public function testBalancePolicyDoesNotAcceptReadOnlyOrWrongGrantControllers(): void
    {
        self::assertFalse($this->hasBalancePolicyGate(\App\Balance\Controller\BalanceAccountsController::class, '__invoke', 'balance-manage'));
        self::assertFalse($this->hasBalancePolicyGate(\App\Balance\Controller\Api\Document\ReverseBalanceDocumentController::class, '__invoke', 'balance-prepare'));
        self::assertTrue($this->hasBalancePolicyGate(\App\Balance\Controller\Api\Article\SaveArticleController::class, '__invoke', 'balance-manage'));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitController(string $controller): array
    {
        if (str_contains($controller, '::')) {
            [$class, $method] = explode('::', $controller, 2);

            return [$class, $method];
        }

        return [$controller, '__invoke'];
    }

    private function isMutatingRoute(\Symfony\Component\Routing\Route $route): bool
    {
        $methods = $route->getMethods();

        // Пустой список — маршрут принимает всё, включая POST. Read-страница обязана
        // объявить methods явно, иначе read-only держится только на честном слове.
        return [] === $methods || [] !== array_intersect($methods, self::MUTATING_METHODS);
    }

    private function hasPublicAccess(string $className, string $methodName): bool
    {
        $reflection = new \ReflectionClass($className);

        if ([] !== $reflection->getAttributes(PublicAccess::class, \ReflectionAttribute::IS_INSTANCEOF)) {
            return true;
        }

        return $reflection->hasMethod($methodName)
            && [] !== $reflection->getMethod($methodName)->getAttributes(PublicAccess::class, \ReflectionAttribute::IS_INSTANCEOF);
    }

    /** Inspect executable actor-call tokens, not strings/comments mentioning a gate. */
    private function hasBalancePolicyGate(string $className, string $methodName, string $policy): bool
    {
        $method = $this->method($className, $methodName);
        if (null === $method || false === $method->getFileName() || false === $method->getStartLine() || false === $method->getEndLine()) {
            return false;
        }
        $expected = match ($policy) {
            'balance-manage' => ['manage'],
            'balance-prepare' => ['prepare'],
            'balance-post' => ['post'],
            'balance-periods' => ['manage_periods', 'reopen_periods'],
            'balance-disabled' => [],
            default => null,
        };
        if (null === $expected) {
            return false;
        }
        if ('balance-disabled' === $policy && !str_contains($this->executableBody($method), 'Response::HTTP_GONE')) {
            return false;
        }
        $lines = explode("\n", (string) file_get_contents($method->getFileName()));
        $source = implode("\n", array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $parts = [];
        foreach (token_get_all('<?php '.$source) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [\T_OPEN_TAG, \T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                    continue;
                }
                $parts[] = \T_CONSTANT_ENCAPSED_STRING === $token[0] ? 'literal:'.substr($token[1], 1, -1) : 'token:'.$token[1];
            } else {
                $parts[] = 'token:'.$token;
            }
        }
        $prefix = ['token:$this', 'token:->', 'token:access', 'token:->', 'token:actor', 'token:(', 'token:$companyId'];
        for ($index = 0; $index < count($parts); ++$index) {
            if (array_slice($parts, $index, count($prefix)) !== $prefix) {
                continue;
            }
            $depth = 1;
            $literals = [];
            for ($next = $index + count($prefix); $next < count($parts) && $depth > 0; ++$next) {
                $part = $parts[$next];
                if ('token:(' === $part) {
                    ++$depth;
                }
                if ('token:)' === $part) {
                    --$depth;
                }
                if (str_starts_with($part, 'literal:')) {
                    $literals[] = substr($part, 8);
                }
            }
            if ([] === array_diff($expected, $literals)) {
                return true;
            }
        }

        return false;
    }

    private function writeConstant(Module $module): string
    {
        return 'ModuleAccess::'.strtoupper($module->value).'_WRITE';
    }

    private function hasWriteAttribute(string $className, string $methodName): bool
    {
        $method = $this->method($className, $methodName);
        $targets = [new \ReflectionClass($className)];
        if (null !== $method) {
            $targets[] = $method;
        }

        foreach ($targets as $target) {
            foreach ($this->grantedAttributes($target) as $value) {
                if (str_starts_with($value, 'module.') && str_ends_with($value, '.write')) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasInlineGate(string $className, string $methodName, Module $module): bool
    {
        $method = $this->method($className, $methodName);
        if (null === $method) {
            return false;
        }

        return str_contains(
            $this->executableBody($method),
            '$this->denyAccessUnlessGranted('.$this->writeConstant($module).')',
        );
    }

    private function isGated(string $className, string $methodName, Module $module): bool
    {
        $method = $this->method($className, $methodName);
        if (null === $method) {
            return false;
        }

        $expected = 'module.'.$module->value.'.write';

        foreach ($this->grantedAttributes($method) as $value) {
            if ($expected === $value || \in_array($value, self::STRICTER_ATTRIBUTES, true)) {
                return true;
            }
        }

        foreach ($this->grantedAttributes(new \ReflectionClass($className)) as $value) {
            if ($expected === $value || \in_array($value, self::STRICTER_ATTRIBUTES, true)) {
                return true;
            }
        }

        // Смешанные GET+POST экшены гейтятся в теле: атрибут на метод закрыл бы и чтение.
        // Признаётся только точная форма с константой своего модуля, а тело читается
        // по PHP-токенам без комментариев и строк — закомментированный вызов не считается.
        return str_contains(
            $this->executableBody($method),
            '$this->denyAccessUnlessGranted('.$this->writeConstant($module).')',
        );
    }

    /** Тело метода без комментариев и строковых литералов. */
    private function executableBody(\ReflectionMethod $method): string
    {
        $file = $method->getFileName();
        $start = $method->getStartLine();
        $end = $method->getEndLine();
        if (false === $file || false === $start || false === $end) {
            return '';
        }

        $lines = explode("\n", (string) file_get_contents($file));
        $source = implode("\n", \array_slice($lines, $start - 1, $end - $start + 1));

        $out = '';
        foreach (token_get_all('<?php '.$source) as $token) {
            if (\is_array($token)) {
                if (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT, \T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE], true)) {
                    continue;
                }
                $out .= $token[1];

                continue;
            }
            $out .= $token;
        }

        return $out;
    }

    private function hasClassLevelWriteGate(string $className): bool
    {
        foreach ($this->grantedAttributes(new \ReflectionClass($className)) as $value) {
            if (str_starts_with($value, 'module.') && str_ends_with($value, '.write')) {
                return true;
            }
        }

        return false;
    }

    private function method(string $className, string $methodName): ?\ReflectionMethod
    {
        $reflection = new \ReflectionClass($className);

        return $reflection->hasMethod($methodName) ? $reflection->getMethod($methodName) : null;
    }

    /**
     * @return list<string>
     */
    private function grantedAttributes(\ReflectionClass|\ReflectionMethod $target): array
    {
        $values = [];
        foreach ($target->getAttributes(IsGranted::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $args = $attribute->getArguments();
            $values[] = (string) ($args[0] ?? $args['attribute'] ?? '');
        }

        return $values;
    }
}
