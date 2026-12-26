<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Deals\Api\Response\ChargeTypeRowResponse;
use App\Deals\DTO\ChargeTypeFormData;
use App\Deals\Service\ChargeTypeManager;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_WRITE)]
final class ChargeTypeSaveController extends AbstractController
{
    #[Route('/api/deals/charge-types', name: 'api_deal_charge_type_create', methods: ['POST'])]
    #[Route('/api/deals/charge-types/{id}', name: 'api_deal_charge_type_update', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
    #[OA\Tag(name: 'Deals')]
    #[OA\Response(response: 200, description: 'Тип расхода', content: new OA\JsonContent(ref: new Model(type: ChargeTypeRowResponse::class)))]
    public function __invoke(ActiveCompanyService $active, ChargeTypeManager $manager, #[CurrentUser] User $user, #[MapRequestPayload] ChargeTypeFormData $data, ?string $id = null): JsonResponse
    {
        $company = $active->getActiveCompany();
        $write = $this->isGranted(ModuleAccess::FINANCE_WRITE);
        $type = null === $id ? $manager->create($data, $user, $company, $write) : $manager->update($id, $data, $user, $company, $write);

        return $this->json(ChargeTypeRowResponse::fromChargeType($type)->toArray());
    }
}
