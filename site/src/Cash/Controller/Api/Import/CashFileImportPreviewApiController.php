<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Request\CashFileImportPreviewRequest;
use App\Cash\Api\Response\CashFileImportPreviewResponse;
use App\Cash\Http\CashFileImportPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** План импорта файла по 50 строк: что создать, что обновить, что пропустить. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/import/file/preview', name: 'api_cash_import_file_preview', methods: ['GET'])]
final class CashFileImportPreviewApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashFileImportPage $page,
    ) {
    }

    #[OA\Get(summary: 'План импорта файла', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Страница плана', content: new OA\JsonContent(ref: new Model(type: CashFileImportPreviewResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 409, description: 'cash_import_lost, cash_import_mapping_required, cash_import_started, cash_import_changed — на какой шаг вернуться')]
    #[OA\Response(response: 422, description: 'Неверный отбор или номер страницы')]
    public function __invoke(Request $request, #[MapQueryString(validationFailedStatusCode: 422)] CashFileImportPreviewRequest $query = new CashFileImportPreviewRequest()): JsonResponse
    {
        ['plan' => $plan, 'payload' => $payload] = $this->page->plan($request->getSession(), $this->companyService->getActiveCompany(), $this->getUser());

        return $this->json((new CashFileImportPreviewResponse($plan, $payload, $query))->toArray(), context: CashFileImportPage::JSON);
    }
}
