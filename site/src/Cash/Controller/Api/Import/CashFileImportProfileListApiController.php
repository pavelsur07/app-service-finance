<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Request\CashPageRequest;
use App\Cash\Api\Response\CashFileImportProfileListResponse;
use App\Cash\Repository\Import\CashFileImportProfileRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Профили сопоставления колонок. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/import/profiles', name: 'api_cash_import_profile_list', methods: ['GET'])]
final class CashFileImportProfileListApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashFileImportProfileRepository $profiles,
    ) {
    }

    #[OA\Get(summary: 'Профили импорта', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Страница по 50 профилей', content: new OA\JsonContent(ref: new Model(type: CashFileImportProfileListResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'Неверный номер страницы')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] CashPageRequest $query = new CashPageRequest()): JsonResponse
    {
        $pager = new Pagerfanta(new QueryAdapter($this->profiles->listQuery((string) $this->companyService->getActiveCompany()->getId())));
        $pager->setMaxPerPage(CashPageRequest::LIMIT)->setAllowOutOfRangePages(true)->setCurrentPage($query->page);

        return $this->json((new CashFileImportProfileListResponse(array_values(iterator_to_array($pager->getCurrentPageResults())), $pager->getNbResults(), $query->page, CashPageRequest::LIMIT))->toArray());
    }
}
