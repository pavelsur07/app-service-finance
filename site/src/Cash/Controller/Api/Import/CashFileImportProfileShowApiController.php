<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Response\CashFileImportProfileResponse;
use App\Cash\Exception\CashImportNotFoundException;
use App\Cash\Repository\Import\CashFileImportProfileRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Профиль для правки. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/import/profiles/{id}', name: 'api_cash_import_profile_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class CashFileImportProfileShowApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashFileImportProfileRepository $profiles,
    ) {
    }

    #[OA\Get(summary: 'Профиль импорта', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Профиль', content: new OA\JsonContent(ref: new Model(type: CashFileImportProfileResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'cash_import_not_found')]
    public function __invoke(string $id): JsonResponse
    {
        return $this->json((new CashFileImportProfileResponse($this->profiles->findOneByIdAndCompanyId($id, (string) $this->companyService->getActiveCompany()->getId()) ?? throw new CashImportNotFoundException('Профиль импорта не найден.')))->toArray());
    }
}
