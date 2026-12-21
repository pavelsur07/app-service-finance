<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Application\Action\DeleteSelfBuyoutAction;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Удалить отметку самовыкупа компании; чужая или удалённая — 404. CSRF — `X-CSRF-Token`. */
#[OA\Tag(name: 'MarketplaceEconomics')]
#[IsGranted('ROLE_COMPANY_USER')]
// подраздел «Маркетплейсов»: своё право «Самовыкупы» (ModuleAccessMap) и чтение маркетплейсов
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[IsGranted(ModuleAccess::SELF_BUYOUTS_WRITE)]
#[Route('/api/marketplace-economics/self-buyouts/{id}', name: 'api_marketplace_economics_self_buyouts_delete', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
final class SelfBuyoutDeleteController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DeleteSelfBuyoutAction $delete,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Delete(summary: 'Удалить отметку самовыкупа', tags: ['MarketplaceEconomics'])]
    #[OA\Response(response: 204, description: 'Удалено')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Отметка не найдена')]
    public function __invoke(string $id): Response
    {
        ($this->delete)((string) $this->activeCompany->getActiveCompany()->getId(), $id, $this->audit->getActorUserId());

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
