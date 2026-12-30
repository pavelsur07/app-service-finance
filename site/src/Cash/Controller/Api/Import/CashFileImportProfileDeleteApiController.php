<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Application\Import\File\DeleteCashFileImportProfileAction;
use App\Cash\Exception\CashImportNotFoundException;
use App\Cash\Repository\Import\CashFileImportProfileRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Удаление профиля. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/import/profiles/{id}', name: 'api_cash_import_profile_delete', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
final class CashFileImportProfileDeleteApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashFileImportProfileRepository $profiles,
        private readonly DeleteCashFileImportProfileAction $delete,
    ) {
    }

    #[OA\Delete(summary: 'Удалить профиль импорта', tags: ['Cash'])]
    #[OA\Response(response: 204, description: 'Удалён')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'cash_import_not_found')]
    public function __invoke(string $id): JsonResponse
    {
        ($this->delete)($this->profiles->findOneByIdAndCompanyId($id, (string) $this->companyService->getActiveCompany()->getId()) ?? throw new CashImportNotFoundException('Профиль импорта не найден.'));

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
