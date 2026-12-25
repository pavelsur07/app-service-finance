<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Api\Request\SaveSelfBuyoutsRequest;
use App\MarketplaceEconomics\Application\Action\SaveSelfBuyoutsAction;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Записать отметки самовыкупа пакетом (форма или исправные строки импорта): всё или ничего.
 * CSRF — заголовок `X-CSRF-Token` (`SelfBuyoutApiCsrfListener`).
 */
#[OA\Tag(name: 'MarketplaceEconomics')]
#[IsGranted('ROLE_COMPANY_USER')]
// подраздел «Маркетплейсов»: своё право «Самовыкупы» (ModuleAccessMap) и чтение маркетплейсов
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[IsGranted(ModuleAccess::SELF_BUYOUTS_WRITE)]
#[Route('/api/marketplace-economics/self-buyouts', name: 'api_marketplace_economics_self_buyouts_save', methods: ['POST'])]
final class SelfBuyoutSaveController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SaveSelfBuyoutsAction $save,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Post(summary: 'Записать отметки самовыкупа', tags: ['MarketplaceEconomics'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: SaveSelfBuyoutsRequest::class)))]
    #[OA\Response(response: 200, description: 'Записано', content: new OA\JsonContent(required: ['saved'], properties: [new OA\Property(property: 'saved', type: 'integer')]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'Неверные отметки: товар не найден, дата в будущем, повтор товара за день, отметка с такой ценой уже есть')]
    #[OA\Response(response: 404, description: 'Изменяемой отметки (id) уже нет')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] SaveSelfBuyoutsRequest $request): JsonResponse
    {
        $inputs = $request->inputs();
        ($this->save)((string) $this->activeCompany->getActiveCompany()->getId(), $inputs, $this->audit->getActorUserId());

        return $this->json(['saved' => \count($inputs)]);
    }
}
