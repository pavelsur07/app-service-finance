<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Query;

use App\Company\Facade\CompanyFacade;
use App\Company\Facade\CounterpartyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Finance\Api\Response\DocumentJournalCategory;
use App\Finance\Api\Response\DocumentJournalChoice;
use App\Finance\Api\Response\DocumentJournalChoices;
use App\Finance\Api\Response\DocumentJournalFilters;
use App\Finance\Api\Response\DocumentJournalForeign;
use App\Finance\Api\Response\DocumentJournalOperation;
use App\Finance\Api\Response\DocumentJournalPage;
use App\Finance\Api\Response\DocumentJournalProject;
use App\Finance\Api\Response\DocumentJournalRow;
use App\Finance\Api\Response\DocumentJournalTotals;
use App\Finance\Application\DTO\DocumentRubRates;
use App\Finance\Application\Service\DocumentPlContribution;
use App\Finance\Application\Service\DocumentRubValuation;
use App\Finance\DTO\DocumentListDTO;
use App\Finance\DTO\DocumentListTotalsDTO;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLFlow;
use App\Finance\Repository\DocumentOperationRepository;
use App\Finance\Repository\DocumentRepository;
use App\Finance\Repository\PLCategoryRepository;

/** Данные журнала. Финансовая оценка и фильтры — те же, что у регистра и прежнего списка. */
final readonly class DocumentJournalQuery
{
    public function __construct(
        private DocumentRepository $documents,
        private DocumentOperationRepository $operations,
        private DocumentPlContribution $contribution,
        private DocumentRubValuation $valuation,
        private CompanyFacade $companyFacade,
        private FinancialResponsibilityCenterFacade $centers,
        private CounterpartyFacade $counterparties,
        private PLCategoryRepository $categories,
    ) {
    }

    public function documents(string $companyId, DocumentListDTO $filters): DocumentJournalPage
    {
        $pager = $this->documents->findByCompany($companyId, $filters);
        $items = array_values(iterator_to_array($pager->getCurrentPageResults()));
        $totals = $this->documents->summarizeByCompany($companyId, $filters);
        if ([] !== $totals->others()) {
            $totals = $this->valuation->addForeign($totals, $this->documents->listForeignOperations($companyId, $filters));
        }

        return new DocumentJournalPage($this->documentRows($companyId, $items), $pager->getNbResults(), $pager->getCurrentPage(), $pager->getMaxPerPage(), self::totals($totals), self::filters($filters), $this->choices($companyId, $filters), null);
    }

    public function operations(string $companyId, DocumentListDTO $filters): DocumentJournalPage
    {
        $pager = $this->operations->paginateForList($companyId, $filters);
        $items = array_values(iterator_to_array($pager->getCurrentPageResults()));
        $documents = [];
        $centerIds = [];
        foreach ($items as $item) {
            $document = $item->getDocument();
            if (null === $document) {
                continue;
            }
            $documents[(string) $document->getId()] = $document;
            $centerIds[] = $item->getResponsibilityCenterId() ?? $document->getResponsibilityCenterId();
        }
        $rates = $this->valuation->forDocuments($documents);
        $names = $this->centerNames($companyId, $centerIds);
        $counts = $this->operations->countByDocuments($companyId, array_keys($documents));
        $rows = [];
        foreach ($items as $item) {
            $document = $item->getDocument();
            if (null === $document) {
                continue;
            }
            $operation = $this->operation($item, $document, $rates, $names);
            $rows[] = $this->row(
                $document,
                $operation->id,
                $counts[(string) $document->getId()] ?? 1,
                [],
                'INCOME' === $operation->nature ? $operation->contribution : null,
                'EXPENSE' === $operation->nature ? $operation->contribution : null,
                null,
                $operation->currency,
                $operation->foreign,
                $operation->refund,
                $names,
                $operation,
            );
        }
        $totals = $this->operations->summarizeForList($companyId, $filters);
        if ([] !== $totals->others()) {
            $totals = $this->valuation->addForeign($totals, $this->operations->listForeignOperations($companyId, $filters));
        }

        return new DocumentJournalPage($rows, $pager->getNbResults(), $pager->getCurrentPage(), $pager->getMaxPerPage(), self::totals($totals), self::filters($filters), $this->choices($companyId, $filters), null);
    }

    public function deleted(string $companyId, DocumentListDTO $filters): DocumentJournalPage
    {
        $limit = \in_array($filters->limit, [20, 30, 50], true) ? $filters->limit : 20;
        $pager = $this->documents->paginateDeletedByCompany($companyId, $filters->page, $limit, $filters->categoryId);
        if ($pager->getCurrentPage() > $pager->getNbPages()) {
            $pager->setCurrentPage(1);
        }
        $items = array_values(iterator_to_array($pager->getCurrentPageResults()));

        return new DocumentJournalPage($this->documentRows($companyId, $items), $pager->getNbResults(), $pager->getCurrentPage(), $pager->getMaxPerPage(), null, self::filters(new DocumentListDTO($filters->company, categoryId: $filters->categoryId)), new DocumentJournalChoices([], [], [], [], [], []), $filters->categoryId);
    }

    /** @param list<Document> $documents
     * @return list<DocumentJournalRow>
     */
    private function documentRows(string $companyId, array $documents): array
    {
        $centerIds = [];
        foreach ($documents as $document) {
            $centerIds[] = $document->getResponsibilityCenterId();
            foreach ($document->getOperations() as $operation) {
                $centerIds[] = $operation->getResponsibilityCenterId();
            }
        }
        $names = $this->centerNames($companyId, $centerIds);
        $rates = $this->valuation->forDocuments($documents);
        $rows = [];
        foreach ($documents as $document) {
            $share = $this->contribution->forDocument($document, $rates);
            $operations = [];
            foreach ($document->getOperations() as $operation) {
                $operations[] = $this->operation($operation, $document, $rates, $names);
            }
            $rows[] = $this->row($document, (string) $document->getId(), \count($operations), $operations, $share['income'], $share['expense'], $share['result'], $share['currency'], self::foreign($share['foreign']), $share['refund'], $names);
        }

        return $rows;
    }

    /**
     * @param list<DocumentJournalOperation> $operations
     * @param array<string, string>          $names
     */
    private function row(Document $document, string $id, int $count, array $operations, ?string $income, ?string $expense, ?string $result, string $currency, ?DocumentJournalForeign $foreign, bool $refund, array $names, ?DocumentJournalOperation $operation = null): DocumentJournalRow
    {
        $counterparty = $document->getCounterparty();

        return new DocumentJournalRow(
            id: $id,
            documentId: (string) $document->getId(),
            date: $document->getDate()->format('Y-m-d'),
            deletedAt: $document->getDeletedAt()?->format('Y-m-d H:i:s'),
            number: $document->getNumber(),
            description: $document->getDescription(),
            type: $document->getType()->value,
            typeLabel: $document->getType()->shortLabel(),
            status: $document->getStatus()->value,
            statusLabel: $document->getStatus()->label(),
            cashTransactionId: $document->getCashTransaction()?->getId(),
            violation: $document->isCreatedWithViolation(),
            refund: $refund,
            payrollManaged: \App\Finance\Enum\PLDocumentSource::PAYROLL === $document->getSource(),
            dealManaged: \App\Finance\Enum\PLDocumentSource::DEALS === $document->getSource(),
            project: $operation->project ?? $document->getProjectDirection()?->getName(),
            responsibilityCenter: $operation->responsibilityCenter ?? self::center($document->getResponsibilityCenterId(), $names),
            counterparty: $operation->counterparty ?? $counterparty?->getDisplayName() ?? $counterparty?->getName(),
            category: $operation->category ?? (1 === $count && isset($operations[0]) ? $operations[0]->category : null),
            operationCount: $count,
            operations: $operations,
            income: $income,
            expense: $expense,
            result: $result,
            currency: $currency,
            foreign: $foreign,
            rawAmount: $operation?->amount,
            comment: $operation?->comment,
        );
    }

    /** @param array<string, string> $names */
    private function operation(DocumentOperation $operation, Document $document, DocumentRubRates $rates, array $names): DocumentJournalOperation
    {
        $share = $this->contribution->forOperation($operation, $rates);
        $counterparty = $operation->getCounterparty() ?? $document->getCounterparty();

        return new DocumentJournalOperation(
            (string) $operation->getId(),
            $operation->getPlCategory()?->getName(),
            ($operation->getProjectDirection() ?? $document->getProjectDirection())?->getName(),
            self::center($operation->getResponsibilityCenterId() ?? $document->getResponsibilityCenterId(), $names),
            $counterparty?->getDisplayName() ?? $counterparty?->getName(),
            $operation->getComment(),
            $operation->getAmount(),
            $share['currency'] ?? DocumentRubRates::currencyOf($document),
            $share['nature'] ?? null,
            $share['amount'] ?? null,
            self::foreign($share['foreign'] ?? null),
            $share['refund'] ?? false,
        );
    }

    /** @param list<string|null> $ids
     * @return array<string,string>
     */
    private function centerNames(string $companyId, array $ids): array
    {
        return $this->centers->getNamesByIds($companyId, array_values(array_unique(array_filter($ids, static fn (?string $id): bool => null !== $id))));
    }

    /** @param array<string,string> $names */
    private static function center(?string $id, array $names): ?string
    {
        return null === $id ? null : ($names[$id] ?? 'ЦФО не найден');
    }

    /** @param array{currency:string, amount:string, rate:string|null}|null $foreign */
    private static function foreign(?array $foreign): ?DocumentJournalForeign
    {
        return null === $foreign ? null : new DocumentJournalForeign($foreign['currency'], $foreign['amount'], $foreign['rate']);
    }

    private static function totals(DocumentListTotalsDTO $totals): DocumentJournalTotals
    {
        return new DocumentJournalTotals($totals->documents, $totals->operations, $totals->income, $totals->expense, $totals->result, $totals->hasUnconverted, $totals->others());
    }

    private static function filters(DocumentListDTO $filters): DocumentJournalFilters
    {
        return new DocumentJournalFilters($filters->q, $filters->dateFrom?->format('Y-m-d'), $filters->dateTo?->format('Y-m-d'), match ($filters->direction) {
            PLFlow::INCOME => 'income',
            PLFlow::EXPENSE => 'expense',
            default => null,
        }, $filters->type?->value, $filters->status?->value, $filters->number, $filters->counterpartyId, $filters->projectDirectionId, $filters->responsibilityCenterId, $filters->categoryId, $filters->amountFrom, $filters->amountTo, $filters->includeChildren && null !== $filters->categoryId);
    }

    private function choices(string $companyId, DocumentListDTO $filters): DocumentJournalChoices
    {
        return new DocumentJournalChoices(
            array_map(static fn (DocumentType $type): DocumentJournalChoice => new DocumentJournalChoice($type->value, $type->shortLabel(), null), DocumentType::cases()),
            array_map(static fn (DocumentStatus $status): DocumentJournalChoice => new DocumentJournalChoice($status->value, $status->label(), null), DocumentStatus::cases()),
            $this->projectChoices($companyId),
            $this->centerChoices($companyId, $filters->responsibilityCenterId),
            $this->counterpartyChoices($companyId, $filters->counterpartyId),
            array_values(array_map(static fn ($category): DocumentJournalCategory => new DocumentJournalCategory((string) $category->getId(), $category->getName(), $category->getParent()?->getId()), $this->categories->findTreeByCompany($filters->company))),
        );
    }

    /** @return list<DocumentJournalProject> */
    private function projectChoices(string $companyId): array
    {
        $projects = $this->companyFacade->listProjectDirectionEntities($companyId, true);
        $parents = [];
        foreach ($projects as $project) {
            $parentId = $project->getParent()?->getId();
            if (null !== $parentId) {
                $parents[$parentId] = true;
            }
        }

        return array_map(static fn ($project): DocumentJournalProject => new DocumentJournalProject((string) $project->getId(), $project->getName(), null, $project->getLevel(), !isset($parents[$project->getId()])), $projects);
    }

    /** @return list<DocumentJournalChoice> */
    private function centerChoices(string $companyId, ?string $selectedId): array
    {
        $centers = $this->centers->getActiveChoices($companyId);
        if (null !== $selectedId && !\in_array($selectedId, array_column($centers, 'id'), true)) {
            $selected = $this->centers->findByIdAndCompany($selectedId, $companyId);
            if (null !== $selected) {
                $centers[] = $selected;
            }
        }

        return array_map(static fn ($center): DocumentJournalChoice => new DocumentJournalChoice($center->id, $center->name, null), $centers);
    }

    /** @return list<DocumentJournalChoice> */
    private function counterpartyChoices(string $companyId, ?string $selectedId): array
    {
        $choices = $this->counterparties->getSelectable($companyId, $selectedId);
        $selected = array_values(array_filter($choices, static fn ($choice): bool => $choice->id === $selectedId));
        $others = array_values(array_filter($choices, static fn ($choice): bool => !$choice->isArchived && $choice->id !== $selectedId));
        usort($others, static fn ($a, $b): int => $a->shownName() <=> $b->shownName());

        return array_map(static fn ($choice): DocumentJournalChoice => new DocumentJournalChoice($choice->id, $choice->shownName(), $choice->inn), [...$selected, ...\array_slice($others, 0, 20)]);
    }
}
