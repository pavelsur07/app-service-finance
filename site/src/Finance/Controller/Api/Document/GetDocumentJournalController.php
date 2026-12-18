<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\Document;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\DocumentJournalPage;
use App\Finance\DTO\DocumentListDTO;
use App\Finance\Infrastructure\Http\DocumentListState;
use App\Finance\Infrastructure\Query\DocumentJournalQuery;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Pagerfanta\Exception\OutOfRangeCurrentPageException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/documents', name: 'api_finance_documents', defaults: ['tab' => 'documents'], methods: ['GET'])]
#[Route('/api/finance/documents/operations', name: 'api_finance_documents_operations', defaults: ['tab' => 'operations'], methods: ['GET'])]
#[Route('/api/finance/documents/deleted', name: 'api_finance_documents_deleted', defaults: ['tab' => 'deleted'], methods: ['GET'])]
final class GetDocumentJournalController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DocumentJournalQuery $journal,
        private readonly DocumentListState $listState,
    ) {
    }

    #[OA\Get(summary: 'Журнал документов ОПиУ активной компании', tags: ['Finance'])]
    #[OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1))]
    #[OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', enum: [20, 30, 50]))]
    #[OA\Parameter(name: 'q', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'dateFrom', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'dateTo', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'direction', in: 'query', schema: new OA\Schema(type: 'string', enum: ['income', 'expense']))]
    #[OA\Parameter(name: 'type', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'number', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'projectDirection', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'counterpartyId', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'responsibilityCenter', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'category', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'includeChildren', in: 'query', schema: new OA\Schema(type: 'string', enum: ['1']))]
    #[OA\Parameter(name: 'amountFrom', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'amountTo', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Страница журнала', content: new OA\JsonContent(ref: new Model(type: DocumentJournalPage::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(Request $request, string $tab): JsonResponse
    {
        $company = $this->activeCompany->getActiveCompany();
        $companyId = (string) $company->getId();
        $query = clone $request->query;
        $filters = DocumentListDTO::fromQuery($company, $query);
        if ('deleted' === $tab) {
            return $this->json($this->journal->deleted($companyId, $filters));
        }
        $operations = 'operations' === $tab;
        try {
            $page = $operations ? $this->journal->operations($companyId, $filters) : $this->journal->documents($companyId, $filters);
        } catch (OutOfRangeCurrentPageException) {
            $query->remove('page');
            $filters = DocumentListDTO::fromQuery($company, $query);
            $page = $operations ? $this->journal->operations($companyId, $filters) : $this->journal->documents($companyId, $filters);
        }
        $normalized = [];
        foreach (get_object_vars($page->filters) as $key => $value) {
            if (\is_string($value)) {
                $normalized[$key] = $value;
            } elseif (true === $value) {
                $normalized[$key] = '1';
            }
        }
        if ($query->has('page')) {
            $normalized['page'] = (string) $page->page;
        }
        if ($query->has('limit')) {
            $normalized['limit'] = (string) $page->limit;
        }
        /** @var InputBag<string> $normalizedQuery */
        $normalizedQuery = new InputBag($normalized);
        $this->listState->remember($companyId, $operations ? 'document_operation_index' : 'document_index', $normalizedQuery);

        return $this->json($page);
    }
}
