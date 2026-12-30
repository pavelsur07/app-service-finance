<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Request\CashPageRequest;
use App\Cash\Api\Response\CashBank1CImportPreviewResponse;
use App\Cash\Http\Bank1CImportPage;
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

/** Предпросмотр загруженной выписки 1С по 100 строк. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/import/bank1c/preview', name: 'api_cash_import_bank1c_preview', methods: ['GET'])]
final class CashBank1CImportPreviewApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly Bank1CImportPage $page,
    ) {
    }

    #[OA\Get(summary: 'Предпросмотр выписки 1С', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Страница выписки', content: new OA\JsonContent(ref: new Model(type: CashBank1CImportPreviewResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 409, description: 'cash_import_lost — загрузить файл заново')]
    #[OA\Response(response: 422, description: 'Неверный номер страницы')]
    public function __invoke(Request $request, #[MapQueryString(validationFailedStatusCode: 422)] CashPageRequest $query = new CashPageRequest()): JsonResponse
    {
        $state = $this->page->state($request->getSession(), $this->companyService->getActiveCompany());

        return $this->json((new CashBank1CImportPreviewResponse($state, $this->page->previewId($state), $query->page))->toArray(), context: CashFileImportPage::JSON);
    }
}
