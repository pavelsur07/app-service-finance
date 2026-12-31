<?php

declare(strict_types=1);

namespace App\Company\Controller\Api\Counterparty;

use App\Company\Application\ArchiveCounterpartyAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/counterparties/{id}/unarchive', name: 'api_counterparties_unarchive', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class UnarchiveCounterpartyController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ArchiveCounterpartyAction $archive,
    ) {
    }

    #[OA\Post(summary: 'Вернуть контрагента из архива', tags: ['Company'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 204, description: 'Готово; повтор ничего не меняет')]
    #[OA\Response(response: 404, description: 'Контрагент не найден')]
    public function __invoke(string $id): JsonResponse
    {
        ($this->archive)((string) $this->activeCompany->getActiveCompany()->getId(), $id, archived: false);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
