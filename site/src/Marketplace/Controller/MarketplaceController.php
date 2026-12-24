<?php

declare(strict_types=1);

namespace App\Marketplace\Controller;

use App\Company\Enum\CompanyModule;
use App\Company\Facade\CompanyModules;
use App\Company\Repository\ProjectDirectionRepository;
use App\Company\Security\ModuleAccess;
use App\Marketplace\Application\Command\SyncConnectionCommand;
use App\Marketplace\Application\DTO\SyncConnectionResult;
use App\Marketplace\Application\ReprocessMarketplacePeriodAction;
use App\Marketplace\Application\SyncConnectionAction;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Entity\MarketplaceListing;
use App\Marketplace\Entity\MarketplaceRawDocument;
use App\Marketplace\Enum\MarketplaceConnectionState;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Infrastructure\Query\RawDocumentsListQuery;
use App\Marketplace\Infrastructure\Security\ConnectionApiKeyCodec;
use App\Marketplace\Message\ReprocessCostsMessage;
use App\Marketplace\Message\SyncOzonRealizationMessage;
use App\Marketplace\Message\TriggerInitialSyncMessage;
use App\Marketplace\Ozon\Application\Action\ProcessOzonRealizationAction;
use App\Marketplace\Ozon\Application\Service\OzonAccrualSyncPlanner;
use App\Marketplace\Ozon\Application\Service\OzonPerformanceConnectionValidator;
use App\Marketplace\Ozon\Exception\OzonPerformanceValidationException;
use App\Marketplace\Ozon\Infrastructure\Api\OzonCredentialValidationStatus;
use App\Marketplace\Ozon\Infrastructure\Api\OzonSellerCredentialValidatorInterface;
use App\Marketplace\Ozon\Infrastructure\Query\OzonRealizationStatusQuery;
use App\Marketplace\Ozon\MessageHandler\SyncOzonAccrualByDayHandler;
use App\Marketplace\Repository\MarketplaceConnectionRepository;
use App\Marketplace\Repository\MarketplaceRawDocumentRepository;
use App\Marketplace\Wildberries\Application\FinancialReport\WbFinancialReportSyncPlannerInterface;
use App\Marketplace\Wildberries\Application\Service\WbFinanceSyncCalendarBuilder;
use App\Marketplace\Wildberries\Application\Service\WbInitialSyncStartDateResolver;
use App\Marketplace\Wildberries\Infrastructure\Api\WildberriesAdapter;
use App\Marketplace\Wildberries\Infrastructure\Query\WbFinanceSyncStatusListQuery;
use App\Shared\Service\ActiveCompanyService;
use App\Shared\Service\AppLogger;
use Doctrine\ORM\EntityManagerInterface;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/marketplace')]
#[IsGranted('ROLE_USER')]
class MarketplaceController extends AbstractController
{
    public function __construct(
        private readonly CompanyModules $modules,
        private readonly ActiveCompanyService $companyService,
        private readonly MarketplaceConnectionRepository $connectionRepository,
        private readonly MarketplaceRawDocumentRepository $rawDocumentRepository,
        private readonly WildberriesAdapter $wildberriesAdapter,
        private readonly OzonRealizationStatusQuery $realizationStatusQuery,
        private readonly RawDocumentsListQuery $rawDocumentsListQuery,
        private readonly ProjectDirectionRepository $projectDirectionRepository,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $messageBus,
        private readonly ReprocessMarketplacePeriodAction $reprocessAction,
        private readonly SyncConnectionAction $syncConnectionAction,
        private readonly WbInitialSyncStartDateResolver $wbInitialSyncStartDateResolver,
        private readonly WbFinancialReportSyncPlannerInterface $wbFinancialReportSyncPlanner,
        private readonly WbFinanceSyncStatusListQuery $wbFinanceSyncStatusListQuery,
        private readonly OzonSellerCredentialValidatorInterface $ozonCredentialValidator,
        private readonly ConnectionApiKeyCodec $connectionApiKeyCodec,
        private readonly AppLogger $appLogger,
        private readonly OzonPerformanceConnectionValidator $ozonPerformanceValidator,
        private readonly WbFinanceSyncCalendarBuilder $wbFinanceSyncCalendarBuilder,
    ) {
    }

    #[Route('', name: 'marketplace_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $page = max(1, $request->query->getInt('page', 1));

        $marketplaceValue = (string) $request->query->get('marketplace', '');
        $selectedMarketplace = MarketplaceType::tryFrom($marketplaceValue);

        $qb = $this->rawDocumentsListQuery->buildQueryBuilder($company, $selectedMarketplace);

        $adapter = new QueryAdapter($qb);

        $rawDocumentsPager = Pagerfanta::createForCurrentPageWithMaxPerPage(
            $adapter,
            $page,
            50,
        );

        $wbFinanceSyncCalendar = null;
        if (null !== $this->connectionRepository->findByMarketplace($company, MarketplaceType::WILDBERRIES)) {
            $today = new \DateTimeImmutable('today');
            $wbFinanceMonth = $this->wbFinanceSyncCalendarBuilder->resolveMonth((string) $request->query->get('month', ''), $today);
            $wbFinanceSyncCalendar = $this->wbFinanceSyncCalendarBuilder->build(
                $this->wbFinanceSyncStatusListQuery->findMonthDays((string) $company->getId(), $wbFinanceMonth),
                $wbFinanceMonth,
                $today,
            );
        }

        return $this->render('marketplace/index.html.twig', [
            'rawDocumentsPager' => $rawDocumentsPager,
            'availableMarketplaces' => MarketplaceType::cases(),
            'selectedMarketplace' => $selectedMarketplace,
            'wbFinanceSyncCalendar' => $wbFinanceSyncCalendar,
        ]);
    }

    #[Route('/connection/create', name: 'marketplace_connection_create', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function createConnection(Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();

        if (!$this->isCsrfTokenValid('marketplace_connection_create', (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }

        $marketplace = MarketplaceType::from($request->request->get('marketplace'));
        $apiKey = trim((string) $request->request->get('api_key', ''));
        $clientId = trim((string) $request->request->get('client_id', ''));
        $name = trim((string) $request->request->get('name', ''));

        if (mb_strlen($name) > MarketplaceConnection::NAME_MAX_LENGTH) {
            $this->addFlash('error', sprintf('Название магазина — не длиннее %d символов.', MarketplaceConnection::NAME_MAX_LENGTH));

            return $this->redirectToRoute('marketplace_connections_index');
        }

        $existing = $this->connectionRepository->findByMarketplace(
            $company,
            $marketplace,
            MarketplaceConnectionType::SELLER,
        );

        if ($existing) {
            $this->addFlash('error', 'Подключение к '.$marketplace->getDisplayName().' уже существует');

            return $this->redirectToRoute('marketplace_connections_index');
        }

        $connection = new MarketplaceConnection(
            Uuid::uuid4()->toString(),
            $company,
            $marketplace
        );
        $this->connectionApiKeyCodec->applyApiKey($connection, $apiKey);
        $connection->rename($name);

        if ($clientId) {
            $connection->setClientId($clientId);
        }

        $ozonValidation = null;
        if (MarketplaceType::OZON === $marketplace) {
            $ozonValidation = $this->ozonCredentialValidator->validate($clientId, $apiKey);

            if ($ozonValidation->isValid()) {
                $connection->setIsActive(true);
                $connection->setLastSyncError(null);
            } else {
                $connection->setIsActive(false);
                $connection->setLastSyncError($ozonValidation->message);
            }
        }

        $this->modules->writeConnection((string) $company->getId(), CompanyModule::MARKETPLACE, function () use ($connection): void {
            $this->em->persist($connection);
            $this->em->flush();
        });

        if (MarketplaceType::WILDBERRIES === $marketplace) {
            $this->wbFinancialReportSyncPlanner->planInitial(
                companyId: (string) $company->getId(),
                connectionId: $connection->getId(),
                startFrom: $this->wbInitialSyncStartDateResolver->resolve($company, $connection),
            );
        } elseif (null === $ozonValidation || $ozonValidation->isValid()) {
            $this->messageBus->dispatch(new TriggerInitialSyncMessage(
                companyId: (string) $company->getId(),
                connectionId: $connection->getId(),
                marketplace: $marketplace->value,
            ));
        }

        if (null !== $ozonValidation && !$ozonValidation->isValid()) {
            $this->addFlash('error', 'Подключение к '.$marketplace->getDisplayName().' создано, но ключ не прошёл проверку: '.$ozonValidation->message);
        } else {
            $this->addFlash('success', 'Подключение к '.$marketplace->getDisplayName().' создано');
        }

        return $this->redirectToRoute('marketplace_connections_index');
    }

    #[Route('/connection/{id}/status', name: 'marketplace_connection_status', methods: ['GET'])]
    public function connectionStatus(string $id): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();

        $connection = $this->connectionRepository->findByIdAndCompany($id, $company);

        if (null === $connection) {
            return $this->json(['error' => 'Not found'], 404);
        }

        $lastSyncAt = $connection->getLastSyncAt();
        $status = match (true) {
            null !== $connection->getLastSyncError() => 'error',
            null !== $lastSyncAt => 'synced',
            default => 'pending',
        };

        return $this->json([
            'status' => $status,
            // Страница перерисовывается, когда состояние уходит из loading; бейдж и действия рисует только сервер.
            'state' => MarketplaceConnectionState::of($connection)->value,
            'lastSyncAt' => $lastSyncAt?->format('d.m.Y H:i'),
            'lastSyncError' => $connection->getLastSyncError()
                ? mb_substr($connection->getLastSyncError(), 0, 100)
                : null,
        ]);
    }

    #[Route('/connection/{id}/test', name: 'marketplace_connection_test', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function testConnection(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();

        $connection = $this->connectionRepository->find($id);

        if (!$connection instanceof MarketplaceConnection || $connection->getCompany()->getId() !== $company->getId()) {
            throw $this->createNotFoundException('Подключение не найдено');
        }

        if (!$this->isCsrfTokenValid('test'.$id, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }

        if (MarketplaceType::OZON === $connection->getMarketplace()
            && MarketplaceConnectionType::SELLER === $connection->getConnectionType()
        ) {
            $result = $this->ozonCredentialValidator->validate($connection->getClientId(), $this->connectionApiKeyCodec->apiKeyFor($connection));

            if ($result->isValid()) {
                $connection->setIsActive(true);
                $connection->setLastSyncError(null);
                $this->flushConnectionChanges((string) $company->getId());

                $this->addFlash('success', 'Подключение работает корректно');
            } else {
                if (OzonCredentialValidationStatus::INVALID_CREDENTIALS === $result->status) {
                    $connection->setIsActive(false);
                }
                $connection->setLastSyncError($result->message);
                $this->flushConnectionChanges((string) $company->getId());

                $this->addFlash('error', 'Ошибка подключения: '.$result->message);
            }

            return $this->redirectToRoute('marketplace_connections_index');
        }

        if (MarketplaceType::OZON === $connection->getMarketplace()
            && MarketplaceConnectionType::PERFORMANCE === $connection->getConnectionType()
        ) {
            try {
                $this->ozonPerformanceValidator->validate(
                    (string) $connection->getClientId(),
                    $this->connectionApiKeyCodec->apiKeyFor($connection),
                );
                $success = true;
            } catch (OzonPerformanceValidationException $e) {
                $success = false;
                $error = $e->getMessage();
            } catch (\Exception $e) {
                // Не ответ API, а сбой у нас (например, ключ не расшифровывается):
                // пользователю — флеш, в лог — предупреждение с причиной.
                $this->appLogger->warning('[ConnectionTest] Ozon Performance check failed before API response', [
                    'company_id' => (string) $company->getId(),
                    'connection_id' => $connection->getId(),
                    'exception_class' => $e::class,
                ]);
                $success = false;
                $error = $e->getMessage();
            }
        } elseif (MarketplaceType::WILDBERRIES === $connection->getMarketplace()) {
            try {
                $success = $this->wildberriesAdapter->authenticate($company);
            } catch (\Exception $e) {
                $success = false;
                $error = $e->getMessage();
            }
        } else {
            $success = false;
            $error = sprintf('проверка для %s не поддерживается', $connection->getMarketplace()->getDisplayName());
        }

        if ($success) {
            $this->addFlash('success', 'Подключение работает корректно');
        } else {
            $this->addFlash('error', 'Ошибка подключения: '.($error ?? 'Неверный API ключ'));
        }

        return $this->redirectToRoute('marketplace_connections_index');
    }

    #[Route('/connection/{id}/sync', name: 'marketplace_connection_sync', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function syncConnection(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $connection = $this->connectionRepository->find($id);

        if (!$connection instanceof MarketplaceConnection || (string) $connection->getCompany()->getId() !== (string) $company->getId()) {
            throw $this->createNotFoundException('Подключение не найдено');
        }

        if (!$this->isCsrfTokenValid('sync'.$id, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }

        if (!$this->canRunManualSync($connection)) {
            $this->addFlash('error', $this->manualSyncBlockedMessage($connection));

            return $this->redirectToRoute('marketplace_connections_index');
        }

        try {
            $cmd = new SyncConnectionCommand(
                companyId: (string) $company->getId(),
                connectionId: $id,
                fromDate: new \DateTimeImmutable('-7 days'),
                toDate: new \DateTimeImmutable(),
            );
            $result = ($this->syncConnectionAction)($cmd);

            $this->addFlash('success', $this->manualSyncScheduledMessage($connection, $result));
        } catch (\DomainException $e) {
            throw $this->createNotFoundException($e->getMessage());
        } catch (\Exception $e) {
            $this->addFlash('error', 'Ошибка загрузки: '.$e->getMessage());
        }

        return $this->redirectToRoute('marketplace_connections_index');
    }

    #[Route('/connection/{id}/sync-period', name: 'marketplace_connection_sync_period', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function syncConnectionPeriod(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $connection = $this->connectionRepository->find($id);

        if (!$connection instanceof MarketplaceConnection || (string) $connection->getCompany()->getId() !== (string) $company->getId()) {
            throw $this->createNotFoundException('Подключение не найдено');
        }

        if (!$this->isCsrfTokenValid('sync_period'.$id, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }

        if (!$this->canRunManualSync($connection)) {
            $this->addFlash('error', $this->manualSyncBlockedMessage($connection));

            return $this->redirectToRoute('marketplace_connections_index');
        }

        $dateFromStr = $request->request->get('date_from');
        $dateToStr = $request->request->get('date_to');

        if (!$dateFromStr || !$dateToStr) {
            $this->addFlash('error', 'Укажите период синхронизации');

            return $this->redirectToRoute('marketplace_connections_index');
        }

        try {
            $fromDate = new \DateTimeImmutable($dateFromStr);
            $toDate = new \DateTimeImmutable($dateToStr.' 23:59:59');
        } catch (\Exception) {
            $this->addFlash('error', 'Неверный формат дат');

            return $this->redirectToRoute('marketplace_connections_index');
        }

        if ($fromDate > $toDate) {
            $this->addFlash('error', 'Дата начала должна быть меньше или равна дате окончания');

            return $this->redirectToRoute('marketplace_connections_index');
        }

        if ($fromDate->diff($toDate)->days > 31) {
            $this->addFlash('error', 'Максимальный период — 31 день');

            return $this->redirectToRoute('marketplace_connections_index');
        }

        try {
            $cmd = new SyncConnectionCommand(
                companyId: (string) $company->getId(),
                connectionId: $id,
                fromDate: $fromDate,
                toDate: $toDate,
            );
            $result = ($this->syncConnectionAction)($cmd);

            $this->addFlash('success', $this->manualSyncScheduledMessage($connection, $result, $fromDate, $toDate));
        } catch (\Exception $e) {
            $this->addFlash('error', 'Ошибка загрузки: '.$e->getMessage());
        }

        return $this->redirectToRoute('marketplace_connections_index');
    }

    #[Route('/connection/{id}/sync-realization', name: 'marketplace_connection_sync_realization', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function syncRealization(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();

        $connection = $this->connectionRepository->find($id);

        if (!$connection || (string) $connection->getCompany()->getId() !== $companyId) {
            throw $this->createNotFoundException('Подключение не найдено');
        }

        if (!$this->isCsrfTokenValid('sync_realization'.$id, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }

        if (MarketplaceType::OZON !== $connection->getMarketplace()) {
            $this->addFlash('warning', 'Загрузка реализации доступна только для Ozon.');

            return $this->redirectToRoute('marketplace_connections_index');
        }

        if (!$this->canRunManualSync($connection)) {
            $this->addFlash('error', $this->manualSyncBlockedMessage($connection));

            return $this->redirectToRoute('marketplace_connections_index');
        }

        $connectionId = $connection->getId();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow'));
        $monthsToSync = $this->resolveRealizationMonths($companyId, $now);

        if (empty($monthsToSync)) {
            $this->addFlash('info', 'Нет месяцев для загрузки реализации.');

            return $this->redirectToRoute('marketplace_connections_index');
        }

        foreach ($monthsToSync as [$year, $month]) {
            $this->messageBus->dispatch(new SyncOzonRealizationMessage(
                companyId: $companyId,
                connectionId: $connectionId,
                year: $year,
                month: $month,
            ));
        }

        $count = count($monthsToSync);
        $this->addFlash(
            'success',
            sprintf(
                'Загрузка реализации запущена: %d %s поставлено в очередь.',
                $count,
                1 === $count ? 'месяц' : ($count < 5 ? 'месяца' : 'месяцев'),
            ),
        );

        return $this->redirectToRoute('marketplace_connections_index');
    }

    #[Route('/raw/{id}/view', name: 'marketplace_raw_view', methods: ['GET'])]
    public function viewRaw(string $id): Response
    {
        $company = $this->companyService->getActiveCompany();

        $rawDoc = $this->rawDocumentRepository->find($id);

        if (!$rawDoc || $rawDoc->getCompany()->getId() !== $company->getId()) {
            throw $this->createNotFoundException();
        }

        return $this->json($rawDoc->getRawData(), 200, [], ['json_encode_options' => \JSON_PRETTY_PRINT]);
    }

    #[Route('/raw/{id}/process-realization', name: 'marketplace_raw_process_realization', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function processRealization(
        string $id,
        Request $request,
        ProcessOzonRealizationAction $action,
    ): Response {
        $company = $this->companyService->getActiveCompany();

        $rawDoc = $this->rawDocumentRepository->find($id);

        if (!$rawDoc || (string) $rawDoc->getCompany()->getId() !== (string) $company->getId()) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('marketplace_raw_process_realization'.$id, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }

        if ('realization' !== $rawDoc->getDocumentType()) {
            $this->addFlash('error', 'Документ не является реализацией.');

            return $this->redirectToRoute('marketplace_index');
        }

        $companyId = (string) $company->getId();
        $rawDocId = (string) $rawDoc->getId();

        try {
            $result = ($action)($companyId, $rawDocId);

            // Различаем первичную обработку и переобработку (повторный запуск)
            if ($result['updated'] > 0) {
                $this->addFlash('success', sprintf(
                    'Реализация переобработана: обновлено строк с возвратами %d, пропущено %d.',
                    $result['updated'],
                    $result['skipped'],
                ));
            } else {
                $this->addFlash('success', sprintf(
                    'Реализация обработана: создано строк %d, пропущено %d.',
                    $result['created'],
                    $result['skipped'],
                ));
            }
        } catch (\Exception $e) {
            // Без этого лога отказ виден только флеш-сообщением: sentry.yaml
            // отключает перехватчики исключений, в GlitchTip уходит только ERROR Monolog.
            $this->appLogger->error('[OzonRealization] Ошибка обработки реализации', $e, [
                'companyId' => $companyId,
                'rawDocumentId' => $rawDocId,
            ]);

            $this->addFlash('error', 'Ошибка обработки реализации: '.$e->getMessage());
        }

        return $this->redirectToRoute('marketplace_index');
    }

    #[Route('/raw/{id}/process-costs', name: 'marketplace_raw_process_costs', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function processCosts(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();

        $rawDoc = $this->rawDocumentRepository->findOneBy(['company' => $company, 'id' => $id]);
        if (!$rawDoc instanceof MarketplaceRawDocument) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('marketplace_raw_process_costs'.$id, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF токен.');
        }

        $isOzonByDay = MarketplaceType::OZON === $rawDoc->getMarketplace()
            && SyncOzonAccrualByDayHandler::DOCUMENT_TYPE === $rawDoc->getDocumentType();
        if ('sales_report' !== $rawDoc->getDocumentType() && !$isOzonByDay) {
            $this->addFlash('error', 'Обработка затрат недоступна для этого типа отчёта.');

            return $this->redirectToMarketplaceIndexFromRequest($request);
        }

        $this->messageBus->dispatch(new ReprocessCostsMessage(
            companyId: (string) $company->getId(),
            rawDocumentId: (string) $rawDoc->getId(),
        ));

        $this->addFlash('success', 'Повторная обработка затрат поставлена в очередь.');

        return $this->redirectToMarketplaceIndexFromRequest($request);
    }

    private function redirectToMarketplaceIndexFromRequest(Request $request): Response
    {
        $query = [];

        $marketplace = (string) $request->request->get('marketplace', '');
        if (null !== MarketplaceType::tryFrom($marketplace)) {
            $query['marketplace'] = $marketplace;
        }

        $page = max(1, $request->request->getInt('page', 1));
        if ($page > 1) {
            $query['page'] = $page;
        }

        return $this->redirectToRoute('marketplace_index', $query);
    }

    #[Route('/reprocess', name: 'marketplace_reprocess', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function reprocess(Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();

        if (!$this->isCsrfTokenValid('marketplace_reprocess', (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }

        $marketplace = $request->request->get('marketplace', '');
        $periodFromStr = $request->request->get('period_from', '');
        $periodToStr = $request->request->get('period_to', '');
        $type = $request->request->get('type', 'all'); // all | sales_report | realization

        if (null === MarketplaceType::tryFrom($marketplace)) {
            $this->addFlash('error', 'Неизвестный маркетплейс: '.$marketplace);

            return $this->redirectToRoute('marketplace_connections_index');
        }

        try {
            $periodFrom = new \DateTimeImmutable($periodFromStr);
            $periodTo = new \DateTimeImmutable($periodToStr);
        } catch (\Exception) {
            $this->addFlash('error', 'Неверный формат дат');

            return $this->redirectToRoute('marketplace_connections_index');
        }

        try {
            $result = ($this->reprocessAction)(
                companyId: (string) $company->getId(),
                marketplace: $marketplace,
                periodFrom: $periodFrom,
                periodTo: $periodTo,
                type: $type,
            );

            $message = sprintf(
                'Переобработка завершена: документов %d, продажи %d, возвраты %d, затраты %d, реализация %d.',
                $result['docs'],
                $result['sales'],
                $result['returns'],
                $result['costs'],
                $result['realization'],
            );

            if ($result['partial_steps'] > 0) {
                $message .= sprintf(
                    ' Частично обработано шагов: %d; сохранено связанных с документом строк: %d.',
                    $result['partial_steps'],
                    $result['linked_rows_preserved'],
                );
            }

            $this->addFlash($result['partial_steps'] > 0 ? 'warning' : 'success', $message);
        } catch (\Exception $e) {
            // Переобработка идёт через тот же ProcessOzonRealizationAction,
            // поэтому падает так же и так же молча — логируем наравне.
            $this->appLogger->error('[Reprocess] Ошибка переобработки', $e, [
                'companyId' => (string) $company->getId(),
                'marketplace' => $marketplace,
                'periodFrom' => $periodFrom->format('Y-m-d'),
                'periodTo' => $periodTo->format('Y-m-d'),
                'type' => $type,
            ]);

            $this->addFlash('error', 'Ошибка переобработки: '.$e->getMessage());
        }

        return $this->redirectToRoute('marketplace_connections_index');
    }

    #[Route('/costs', name: 'marketplace_costs_index', methods: ['GET'])]
    public function costsIndex(Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $query = $request->query->all();

        $categoryId = $this->uuidOrNull($query['category'] ?? null);
        $mapped = $this->resolveMapped($query['mapped'] ?? null);
        $now = new \DateTimeImmutable();

        $defaultDateFrom = $now->modify('first day of this month')->setTime(0, 0);
        $defaultDateTo = $now->modify('last day of this month')->setTime(23, 59, 59);

        $marketplace = $this->resolveMarketplace($query['marketplace'] ?? null);
        $dateFrom = $this->resolveDate($query['date_from'] ?? null, $defaultDateFrom);
        $dateTo = $this->resolveDate($query['date_to'] ?? null, $defaultDateTo)->setTime(23, 59, 59);

        $queryBuilder = $this->em->getRepository(\App\Marketplace\Entity\MarketplaceCost::class)
            ->getByCompanyQueryBuilder($company, $marketplace, $dateFrom, $dateTo);

        if ('linked' === $mapped) {
            $queryBuilder->andWhere('c.listing IS NOT NULL');
        } elseif ('general' === $mapped) {
            $queryBuilder->andWhere('c.listing IS NULL');
        } else {
            $mapped = 'all';
        }

        if ($categoryId) {
            $queryBuilder->andWhere('c.category = :category')
                ->setParameter('category', $categoryId);
        }

        $page = max(1, $request->query->getInt('page', 1));
        $adapter = new QueryAdapter($queryBuilder);
        $pagerfanta = Pagerfanta::createForCurrentPageWithMaxPerPage(
            $adapter,
            $page,
            50
        );

        $categories = $this->em->getRepository(\App\Marketplace\Entity\MarketplaceCostCategory::class)
            ->findByCompany($company);

        $routeParams = [
            'category' => $categoryId,
            'mapped' => $mapped,
            'marketplace' => $marketplace->value,
            'date_from' => $dateFrom->format('Y-m-d'),
            'date_to' => $dateTo->format('Y-m-d'),
        ];

        return $this->render('marketplace/costs.html.twig', [
            'pager' => $pagerfanta,
            'categories' => $categories,
            'selectedCategoryId' => $categoryId,
            'mapped' => $mapped,
            'availableMarketplaces' => MarketplaceType::cases(),
            'selectedMarketplace' => $marketplace->value,
            'selectedDateFrom' => $dateFrom->format('Y-m-d'),
            'selectedDateTo' => $dateTo->format('Y-m-d'),
            'routeParams' => $routeParams,
        ]);
    }

    #[Route('/products', name: 'marketplace_products_index', methods: ['GET'])]
    public function productsIndex(Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $page = max(1, $request->query->getInt('page', 1));

        $qb = $this->em->getRepository(MarketplaceListing::class)
            ->createQueryBuilder('l')
            ->leftJoin('l.product', 'p')
            ->where('l.company = :company')
            ->setParameter('company', $company)
            ->orderBy('l.createdAt', \SortDirection::Descending);

        $pagerfanta = Pagerfanta::createForCurrentPageWithMaxPerPage(
            new QueryAdapter($qb),
            $page,
            50,
        );

        return $this->render('marketplace/products.html.twig', [
            'pager' => $pagerfanta,
        ]);
    }

    #[Route('/connection/{id}/toggle', name: 'marketplace_connection_toggle', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function toggleConnection(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();

        $connection = $this->connectionRepository->find($id);

        if (!$connection || $connection->getCompany()->getId() !== $company->getId()) {
            throw $this->createNotFoundException('Подключение не найдено');
        }

        if (!$this->isCsrfTokenValid('toggle'.$id, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if ($connection->isActive()) {
            $connection->setIsActive(false);
            $this->flushConnectionChanges((string) $company->getId());

            $this->addFlash('success', 'Подключение деактивировано');

            return $this->redirectToRoute('marketplace_connections_index');
        }

        if (MarketplaceType::OZON === $connection->getMarketplace()
            && MarketplaceConnectionType::SELLER === $connection->getConnectionType()
        ) {
            $result = $this->ozonCredentialValidator->validate($connection->getClientId(), $this->connectionApiKeyCodec->apiKeyFor($connection));

            if (!$result->isValid()) {
                $connection->setIsActive(false);
                $connection->setLastSyncError($result->message);
                $this->flushConnectionChanges((string) $company->getId());

                $this->addFlash('error', 'Подключение не активировано: '.$result->message);

                return $this->redirectToRoute('marketplace_connections_index');
            }

            $connection->setLastSyncError(null);
        }

        $connection->setIsActive(true);
        $this->flushConnectionChanges((string) $company->getId());

        $this->addFlash('success', 'Подключение активировано');

        return $this->redirectToRoute('marketplace_connections_index');
    }

    #[Route('/connection/{id}/delete', name: 'marketplace_connection_delete', methods: ['POST'])]
    #[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
    public function deleteConnection(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();

        $connection = $this->connectionRepository->find($id);

        if (!$connection || $connection->getCompany()->getId() !== $company->getId()) {
            throw $this->createNotFoundException('Подключение не найдено');
        }

        if (!$this->isCsrfTokenValid('delete'.$id, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->em->remove($connection);
        $this->flushConnectionChanges((string) $company->getId());

        $this->addFlash('success', 'Подключение удалено');

        return $this->redirectToRoute('marketplace_connections_index');
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * @return array<int, array{0: int, 1: int}> [[year, month], ...]
     */
    private function resolveRealizationMonths(string $companyId, \DateTimeImmutable $now): array
    {
        $lastClosed = $now->modify('first day of last month');
        $lastClosedYear = (int) $lastClosed->format('Y');
        $currentYear = (int) $now->format('Y');

        if ($lastClosedYear < $currentYear) {
            return [];
        }

        $lastClosedMonth = (int) $lastClosed->format('n');
        $loadedMonths = $this->realizationStatusQuery->loadedMonths($companyId);

        $months = [];
        $cursor = new \DateTimeImmutable(sprintf('%d-01-01', $currentYear));

        while (true) {
            $year = (int) $cursor->format('Y');
            $month = (int) $cursor->format('n');

            if ($year > $lastClosedYear || ($year === $lastClosedYear && $month > $lastClosedMonth)) {
                break;
            }

            $key = sprintf('%d-%02d', $year, $month);

            if (!in_array($key, $loadedMonths, true)) {
                $months[] = [$year, $month];
            }

            $cursor = $cursor->modify('+1 month');
        }

        return $months;
    }

    private function stringOrNull(mixed $raw): ?string
    {
        if (!is_string($raw) || '' === $raw) {
            return null;
        }

        return $raw;
    }

    private function uuidOrNull(mixed $raw): ?string
    {
        $value = $this->stringOrNull($raw);
        if (null === $value || !Uuid::isValid($value)) {
            return null;
        }

        return $value;
    }

    private function resolveMapped(mixed $raw): string
    {
        $value = $this->stringOrNull($raw);

        if ('all' === $value || 'linked' === $value || 'general' === $value) {
            return $value;
        }

        return 'all';
    }

    private function resolveMarketplace(mixed $raw): MarketplaceType
    {
        $value = $this->stringOrNull($raw);
        if (null === $value) {
            return MarketplaceType::OZON;
        }

        return MarketplaceType::tryFrom($value) ?? MarketplaceType::OZON;
    }

    private function resolveDate(mixed $raw, \DateTimeImmutable $default): \DateTimeImmutable
    {
        $value = $this->stringOrNull($raw);
        if (null === $value) {
            return $default;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (false === $date || $date->format('Y-m-d') !== $value) {
            return $default;
        }

        return $date;
    }

    private function manualSyncScheduledMessage(
        MarketplaceConnection $connection,
        SyncConnectionResult $result,
        ?\DateTimeImmutable $requestedFrom = null,
        ?\DateTimeImmutable $requestedTo = null,
    ): string {
        if (MarketplaceType::WILDBERRIES === $connection->getMarketplace()) {
            if (null === $requestedFrom || null === $requestedTo) {
                return sprintf('Запланировано %d задач синхронизации WB.', $result->scheduledCount);
            }

            return sprintf(
                'Запланировано %d задач синхронизации WB за период %s — %s.',
                $result->scheduledCount,
                $requestedFrom->format('d.m.Y'),
                $requestedTo->format('d.m.Y'),
            );
        }

        if (null === $result->firstDay || null === $result->lastDay) {
            return $result->clampedToSafeDay
                ? sprintf(
                    'Новых задач нет: дни до %s уже загружены из прежнего источника.',
                    (new \DateTimeImmutable(OzonAccrualSyncPlanner::EARLIEST_SAFE_DAY))->format('d.m.Y'),
                )
                : 'Новых задач нет: начисления Ozon загружаются по вчерашний день включительно.';
        }

        $message = sprintf(
            'Запланировано %d задач загрузки начислений Ozon за %s — %s.',
            $result->scheduledCount,
            (new \DateTimeImmutable($result->firstDay))->format('d.m.Y'),
            (new \DateTimeImmutable($result->lastDay))->format('d.m.Y'),
        );

        if ($result->clampedToSafeDay) {
            $message .= sprintf(
                ' Дни до %s уже загружены из прежнего источника.',
                (new \DateTimeImmutable(OzonAccrualSyncPlanner::EARLIEST_SAFE_DAY))->format('d.m.Y'),
            );
        }

        return $message;
    }

    /**
     * Кнопку в разметке мало: страница могла быть открыта до того, как ключ
     * отвергли, и её CSRF-токен всё ещё действителен. Запрет обязан жить на
     * сервере, иначе ручной запуск по мёртвому ключу продолжает порождать
     * заведомо падающие задания.
     */
    private function canRunManualSync(MarketplaceConnection $connection): bool
    {
        return $connection->isActive() && !$connection->getAuthStatus()->isFailed();
    }

    private function manualSyncBlockedMessage(MarketplaceConnection $connection): string
    {
        if (!$connection->isActive()) {
            return 'Синхронизация недоступна: подключение неактивно.';
        }

        if ($connection->getAuthStatus()->isFailed()) {
            return 'Синхронизация недоступна: маркетплейс не принимает ключ. Обновите ключ в настройках подключения.';
        }

        return 'Синхронизация недоступна.';
    }

    /**
     * Редактирование настроек подключения — API ключ, проект ОПиУ.
     *
     * GET  /marketplace/connection/{id}/edit  — форма
     * POST /marketplace/connection/{id}/edit  — сохранение
     */
    #[Route('/connection/{id}/edit', name: 'marketplace_connection_edit', methods: ['GET', 'POST'])]
    public function editConnection(string $id, Request $request): Response
    {
        // Один экшен на GET и POST: read покрыт ModuleAccessSubscriber, write гейтим здесь.
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::MARKETPLACE_WRITE);
        }

        $company = $this->companyService->getActiveCompany();
        $connection = $this->connectionRepository->findByIdAndCompany($id, $company);

        if (null === $connection) {
            throw $this->createNotFoundException('Подключение не найдено');
        }

        // Кабинет называется по Seller: название рекламного подключения рядом с ним нигде не видно.
        $canRename = MarketplaceConnectionType::SELLER === $connection->getConnectionType()
            || null === $this->connectionRepository->findByCompanyMarketplaceAndType($company, $connection->getMarketplace(), MarketplaceConnectionType::SELLER);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('marketplace_connection_edit'.$id, (string) $request->request->get('_token', ''))) {
                throw $this->createAccessDeniedException('Недействительный CSRF-токен');
            }

            $projectId = trim((string) $request->request->get('project_direction_id', '')) ?: null;
            $name = trim((string) $request->request->get('name', ''));

            if (mb_strlen($name) > MarketplaceConnection::NAME_MAX_LENGTH) {
                $this->addFlash('error', sprintf('Название магазина — не длиннее %d символов.', MarketplaceConnection::NAME_MAX_LENGTH));

                return $this->redirectToRoute('marketplace_connection_edit', ['id' => $id]);
            }

            // Форма без поля (открыта до выката) не стирает название.
            if ($canRename && $request->request->has('name')) {
                $connection->rename($name);
            }
            $connection->setProjectDirectionId($projectId);

            $this->flushConnectionChanges((string) $company->getId());

            $this->addFlash('success', 'Настройки сохранены');

            return $this->redirectToRoute('marketplace_connections_index');
        }

        // Список проектов для выбора
        $projectDirections = $this->projectDirectionRepository->findBy(
            ['company' => $company],
            ['sort' => 'ASC', 'name' => 'ASC'],
        );

        return $this->render('marketplace/connection/edit.html.twig', [
            'connection' => $connection,
            'project_directions' => $projectDirections,
            'can_rename' => $canRename,
            'can_update_api_key' => MarketplaceConnectionType::SELLER === $connection->getConnectionType()
                && in_array($connection->getMarketplace(), [MarketplaceType::OZON, MarketplaceType::WILDBERRIES], true),
        ]);
    }

    private function flushConnectionChanges(string $companyId): void
    {
        $this->modules->writeConnection($companyId, CompanyModule::MARKETPLACE, function (): void {
            $this->em->flush();
        });
    }
}
