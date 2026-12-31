<?php

declare(strict_types=1);

namespace App\Company\Controller\Api\Counterparty;

use App\Company\Api\Response\CounterpartyRow;
use App\Company\Domain\Service\CounterpartyDisplayNameSuggestion;
use App\Company\Exception\CounterpartyNotFoundException;
use App\Company\Repository\CounterpartyRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/counterparties/{id}', name: 'api_counterparties_get', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class GetCounterpartyController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly CounterpartyRepository $counterparties,
        private readonly CounterpartyDisplayNameSuggestion $suggestion,
    ) {
    }

    #[OA\Get(summary: 'Карточка контрагента', tags: ['Company'])]
    #[OA\Response(response: 200, description: 'Контрагент', content: new OA\JsonContent(ref: new Model(type: CounterpartyRow::class)))]
    #[OA\Response(response: 404, description: 'Контрагент не найден')]
    public function __invoke(string $id): JsonResponse
    {
        $item = $this->counterparties->findOneByIdAndCompany($id, (string) $this->activeCompany->getActiveCompany()->getId()) ?? throw new CounterpartyNotFoundException();

        return $this->json(CounterpartyRow::of($item, $this->suggestion->for($item)));
    }
}
