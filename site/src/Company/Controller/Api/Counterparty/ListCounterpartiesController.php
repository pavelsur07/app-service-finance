<?php

declare(strict_types=1);

namespace App\Company\Controller\Api\Counterparty;

use App\Company\Api\Request\CounterpartyListRequest;
use App\Company\Api\Response\CounterpartyList;
use App\Company\Api\Response\CounterpartyRow;
use App\Company\Domain\Service\CounterpartyDisplayNameSuggestion;
use App\Company\Entity\Counterparty;
use App\Company\Repository\CounterpartyRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/counterparties', name: 'api_counterparties_list', methods: ['GET'])]
final class ListCounterpartiesController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly CounterpartyRepository $counterparties,
        private readonly CounterpartyDisplayNameSuggestion $suggestion,
    ) {
    }

    #[OA\Get(summary: 'Справочник контрагентов', tags: ['Company'])]
    #[OA\Response(response: 200, description: 'Страница списка', content: new OA\JsonContent(ref: new Model(type: CounterpartyList::class)))]
    #[OA\Response(response: 422, description: 'Неверный отбор или страница')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] CounterpartyListRequest $request = new CounterpartyListRequest()): JsonResponse
    {
        $company = $this->activeCompany->getActiveCompany();
        $query = $this->counterparties->createListQueryBuilder($company, $request->type, $request->q, $request->show_archived);
        // Без join'ов: fetchJoinCollection не нужен.
        $total = \count(new Paginator($query, false));
        // Архивация последней строки страницы не должна уводить на несуществующую страницу.
        $page = min($request->page, max(1, (int) ceil($total / $request->limit)));
        $items = array_values($query->setFirstResult(($page - 1) * $request->limit)->setMaxResults($request->limit)->getQuery()->getResult());

        return $this->json(new CounterpartyList(
            array_map(fn (Counterparty $item): CounterpartyRow => CounterpartyRow::of($item, $this->suggestion->for($item)), $items),
            $total,
            $request->show_archived ? $this->counterparties->countArchivedInList($company, $request->type, $request->q) : 0,
            $page,
            $request->limit,
        ));
    }
}
