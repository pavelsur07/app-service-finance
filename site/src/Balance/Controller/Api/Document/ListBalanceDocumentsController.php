<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Document;

use App\Balance\Api\Response\BalanceJournalPage;
use App\Balance\Api\Response\BalanceJournalRow;
use App\Balance\Infrastructure\Query\JournalQuery;
use App\Balance\Security\BalanceAccess;
use App\Company\Facade\CompanyFacade;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/documents', name: 'api_balance_documents_list', methods: ['GET'])]
final class ListBalanceDocumentsController extends AbstractController
{
    private const array FILTERS = ['search', 'status', 'kind', 'source', 'from', 'to', 'account_id', 'author_id'];

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly JournalQuery $query,
        private readonly CompanyFacade $companies,
    ) {
    }

    #[OA\Get(summary: 'Документы баланса: отбор, счётчики вкладок, счета и сумма', tags: ['Balance'])]
    #[OA\Parameter(name: 'search', in: 'query', description: 'Номер («45», «№ 45») или часть основания', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['draft', 'posted']))]
    #[OA\Parameter(name: 'kind', in: 'query', schema: new OA\Schema(type: 'string', enum: ['opening', 'operation', 'correction', 'reversal']))]
    #[OA\Parameter(name: 'source', in: 'query', description: '`cash` — из ДДС, `other` — кроме ДДС', schema: new OA\Schema(type: 'string', enum: ['cash', 'other']))]
    #[OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'account_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'author_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', default: 1))]
    #[OA\Response(response: 200, description: 'Страница списка', content: new OA\JsonContent(ref: new Model(type: BalanceJournalPage::class)))]
    #[OA\Response(response: 422, description: 'balance_validation_failed — неверный фильтр')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $manage = $this->access->permissions($companyId)['manage'];
        $filters = [];
        foreach (self::FILTERS as $key) {
            $filters[$key] = $request->query->getString($key);
        }
        $journal = $this->query->page($companyId, $filters, $request->query->getInt('page', 1));
        $authors = array_column($this->companies->listMembers($companyId), 'label', 'id');

        return $this->json(new BalanceJournalPage(
            $journal['counts'],
            $journal['total'],
            $journal['page'],
            JournalQuery::PER_PAGE,
            array_map(static fn (array $row): BalanceJournalRow => BalanceJournalRow::of($row, $authors[$row['author_id']] ?? 'Бывший участник', $manage), $journal['items']),
        ));
    }
}
