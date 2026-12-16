<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Company\Facade\CompanyFacade;
use App\Company\Facade\CounterpartyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Finance\Application\Service\DocumentPlContribution;
use App\Finance\Application\Service\DocumentRubValuation;
use App\Finance\Application\Service\PLCategoryTreeBuilder;
use App\Finance\DTO\DocumentListDTO;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Infrastructure\Http\DocumentListState;
use App\Finance\Repository\DocumentOperationRepository;
use App\Finance\Repository\PLCategoryRepository;
use App\Shared\Service\ActiveCompanyService;
use Pagerfanta\Exception\OutOfRangeCurrentPageException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Вкладка «Операции» раздела «Документы ОПиУ»: плоский список операций документов
 * с теми же фильтрами, что у вкладки документов.
 */
#[IsGranted('ROLE_USER')]
final class DocumentOperationIndexController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompanyService,
        private readonly DocumentOperationRepository $operationRepository,
        private readonly DocumentPlContribution $plContribution,
        private readonly DocumentRubValuation $rubValuation,
        private readonly CompanyFacade $companyFacade,
        private readonly FinancialResponsibilityCenterFacade $responsibilityCenterFacade,
        private readonly PLCategoryRepository $categoryRepository,
        private readonly DocumentListState $listState,
        private readonly PLCategoryTreeBuilder $treeBuilder,
        private readonly CounterpartyFacade $counterpartyFacade,
    ) {
    }

    // Приоритет выше `/documents/{id}`: у роутов документа id без требования формата,
    // и без приоритета «operations» ушло бы туда как id документа.
    #[Route('/documents/operations', name: 'document_operation_index', methods: ['GET'], priority: 10)]
    public function __invoke(Request $request): Response
    {
        $company = $this->activeCompanyService->getActiveCompany();
        $companyId = (string) $company->getId();
        $filters = DocumentListDTO::fromQuery($company, $request->query);

        try {
            $pager = $this->operationRepository->paginateForList($companyId, $filters);
        } catch (OutOfRangeCurrentPageException) {
            // Запомненная страница могла опустеть после удаления — фильтры сохраняются, страница первая.
            return $this->redirectToRoute('document_operation_index', array_diff_key($request->query->all(), ['page' => true]));
        }
        $this->listState->remember($companyId, 'document_operation_index', $request->query);
        /** @var list<DocumentOperation> $items */
        $items = array_values(iterator_to_array($pager->getCurrentPageResults()));

        $documentIds = [];
        $responsibilityCenterIds = [];
        foreach ($items as $operation) {
            $documentIds[] = (string) $operation->getDocument()?->getId();
            $responsibilityCenterIds[] = $operation->getResponsibilityCenterId() ?? $operation->getDocument()?->getResponsibilityCenterId();
        }
        $documentIds = array_values(array_unique($documentIds));

        $rates = $this->rubValuation->forDocuments(array_filter(array_map(static fn (DocumentOperation $operation) => $operation->getDocument(), $items)));
        $contributions = [];
        foreach ($items as $operation) {
            $contributions[(string) $operation->getId()] = $this->plContribution->forOperation($operation, $rates);
        }
        $totals = $this->operationRepository->summarizeForList($companyId, $filters);
        if ([] !== $totals->others()) {
            $totals = $this->rubValuation->addForeign($totals, $this->operationRepository->listForeignOperations($companyId, $filters));
        }

        return $this->render('document/operations.html.twig', [
            'items' => $items,
            'contributions' => $contributions,
            'operationCounts' => $this->operationRepository->countByDocuments($companyId, $documentIds),
            'pager' => $pager,
            'limit' => $pager->getMaxPerPage(),
            'filters' => $filters,
            'totals' => $totals,
            'responsibilityCenterNames' => $this->responsibilityCenterFacade->getNamesByIds(
                $companyId,
                array_values(array_unique(array_filter($responsibilityCenterIds, static fn (?string $id): bool => null !== $id))),
            ),
            'projectDirections' => $this->companyFacade->listProjectDirectionEntities($companyId, true),
            'responsibilityCenters' => $this->responsibilityCenterFacade->getActiveChoices($companyId),
            'categories' => $categories = $this->categoryRepository->findTreeByCompany($company),
            'categoryTree' => $this->treeBuilder->build($categories),
            'counterparties' => $this->counterpartyFacade->getSelectable($companyId, $filters->counterpartyId),
        ]);
    }
}
