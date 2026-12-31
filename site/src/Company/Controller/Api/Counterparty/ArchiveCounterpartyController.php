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
#[Route('/api/counterparties/{id}/archive', name: 'api_counterparties_archive', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class ArchiveCounterpartyController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ArchiveCounterpartyAction $archive,
    ) {
    }

    #[OA\Post(summary: 'Отправить контрагента в архив', tags: ['Company'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 204, description: 'Готово; повтор ничего не меняет')]
    #[OA\Response(response: 404, description: 'Контрагент не найден')]
    public function __invoke(string $id): JsonResponse
    {
        ($this->archive)((string) $this->activeCompany->getActiveCompany()->getId(), $id, archived: true);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
