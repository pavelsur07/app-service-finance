<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Request\CashImportLogListRequest;
use App\Cash\Api\Request\CashPageRequest;
use App\Cash\Api\Response\CashImportLogListResponse;
use App\Cash\Http\CashFileImportPage;
use App\Cash\Repository\Import\ImportLogRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Журнал импортов: 1С, файлы и загрузки банка. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/import/logs', name: 'api_cash_import_log_list', methods: ['GET'])]
final class CashImportLogListApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly ImportLogRepository $logs,
    ) {
    }

    #[OA\Get(summary: 'Журнал импортов', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Страница по 50 записей, новые — первыми', content: new OA\JsonContent(ref: new Model(type: CashImportLogListResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'validation_failed — неверные даты или страница')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] CashImportLogListRequest $query = new CashImportLogListRequest()): JsonResponse
    {
        $pager = $this->logs->paginateByCompany($this->companyService->getActiveCompany(), $query->page, CashPageRequest::LIMIT, ['source' => $query->source, 'dateFrom' => $query->dateFrom, 'dateTo' => $query->dateTo]);

        return $this->json((new CashImportLogListResponse(array_values(iterator_to_array($pager->getCurrentPageResults())), $pager->getNbResults(), $query->page, CashPageRequest::LIMIT))->toArray(), context: CashFileImportPage::JSON);
    }
}
