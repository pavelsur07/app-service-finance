<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Api\Response\CashTransactionCardResponse;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Http\CashTransactionPage;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Facade\CounterpartyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;

/** Карточка операции ДДС: постоянное число запросов при любом числе строк разбивки и документов. */
final readonly class CashTransactionCardQuery
{
    private const array IMPORT_SOURCES = ['file' => 'Импорт из файла', 'telegram' => 'Telegram', 'mcp' => 'MCP'];

    public function __construct(
        private CashTransactionRepository $transactions,
        private CashTransferRepository $transfers,
        private CashflowCategoryRepository $categories,
        private CashTransactionService $service,
        private CashTransactionPage $page,
        private CounterpartyFacade $counterparties,
        private FinancialResponsibilityCenterFacade $centers,
    ) {
    }

    public function card(CashTransaction $tx, bool $canWrite): CashTransactionCardResponse
    {
        $company = $tx->getCompany();
        $companyId = (string) $company->getId();
        $this->categories->findTreeByCompany($company); // Родители статей — одним запросом.
        $this->transactions->warmSplits([$tx]);
        $this->transactions->warmDocuments([$tx]);
        $transfer = $this->transfers->findOneByTransactionAndCompanyId($tx, $companyId);
        $documents = $this->page->getDocumentsForTransaction($tx);
        $counterparty = $tx->getCounterparty();
        $names = $this->counterparties->getLabelsByIds($companyId, array_values(array_unique(array_filter([
            $counterparty?->getId(),
            ...array_map(static fn (Document $document): ?string => $document->getCounterparty()?->getId(), $documents),
        ]))));
        $project = $tx->getProjectDirection();
        $category = $tx->getCashflowCategory();
        $summary = $this->service->pnlSummary($tx);
        $changeable = $canWrite && null === $transfer && !$tx->isDeleted();

        return new CashTransactionCardResponse([
            'id' => (string) $tx->getId(),
            'occurred_at' => $tx->getOccurredAt()->format('Y-m-d'),
            'direction' => $tx->getDirection()->value,
            'amount' => $tx->getAmount(),
            'currency' => $tx->getCurrency(),
            'account' => ['id' => (string) $tx->getMoneyAccount()->getId(), 'name' => $tx->getMoneyAccount()->getCompany() === $company ? $tx->getMoneyAccount()->getName() : 'Счёт недоступен'],
            'description' => $tx->getDescription(),
            // Чужая ссылка (данные испорчены в обход приложения) не раскрывает название: нет подписи компании — нет поля.
            'counterparty' => null === $counterparty || !isset($names[(string) $counterparty->getId()]) ? null : [
                'id' => (string) $counterparty->getId(),
                'name' => $names[(string) $counterparty->getId()],
                'is_archived' => $counterparty->isArchived(),
            ],
            'project' => null === $project || $project->getCompany() !== $company ? null : ['id' => (string) $project->getId(), 'name' => $project->getName()],
            'responsibility_center' => $this->center($tx->getResponsibilityCenterId(), $companyId),
            'category' => null === $category || $category->getCompany() !== $company ? null : ['id' => (string) $category->getId(), 'name' => $category->getName()],
            'splits' => array_values(array_map(static fn (CashTransactionSplit $split): array => [
                'category_id' => (string) $split->getCashflowCategory()->getId(),
                'path' => $split->getCashflowCategory()->getCompany() === $company ? self::path($split->getCashflowCategory()) : ['Статья недоступна'],
                'amount' => $split->getAmount(),
            ], $tx->getSplits()->toArray())),
            'source' => self::source($tx),
            'documents' => array_map(static fn (Document $document): array => [
                'id' => (string) $document->getId(),
                'number' => $document->getNumber(),
                'date' => $document->getDate()->format('Y-m-d'),
                'description' => $document->getDescription(),
                'counterparty' => $names[(string) $document->getCounterparty()?->getId()] ?? null,
                'amount' => array_reduce(
                    $document->getOperations()->toArray(),
                    static fn (string $sum, DocumentOperation $operation): string => bcadd($sum, $operation->getAmount(), 2),
                    '0.00',
                ),
            ], $documents),
            'pnl' => $summary + ['state' => match (true) {
                [] === $documents => 'none',
                0 === bccomp($summary['unallocated'], '0', 2) => 'full',
                1 === bccomp($summary['unallocated'], '0', 2) => 'partial',
                default => 'over',
            }],
            'is_transfer' => null !== $transfer || $tx->isTransfer(),
            'transfer_id' => $transfer?->getId(),
            'created_at' => $tx->getCreatedAt()->format(\DATE_ATOM),
            'updated_at' => $tx->getUpdatedAt()->format(\DATE_ATOM),
            'deleted_at' => $tx->getDeletedAt()?->format(\DATE_ATOM),
            'actions' => [
                'edit' => $changeable,
                'delete' => $changeable,
                'restore' => $canWrite && null === $transfer && $tx->isDeleted(),
                'create_document' => $changeable ? CashTransactionPage::createFrom($tx) : null,
            ],
        ]);
    }

    /** @return array{id: string, label: string, is_archived: bool}|null */
    private function center(?string $id, string $companyId): ?array
    {
        $center = null === $id ? null : $this->centers->findByIdAndCompany($id, $companyId);

        return null === $center ? null : ['id' => $center->id, 'label' => sprintf('%s [%s]', $center->name, $center->code), 'is_archived' => !$center->isActive()];
    }

    /** @return list<string> */
    private static function path(CashflowCategory $category): array
    {
        $path = [];
        // Чужой родитель и цикл возможны только в испорченных данных: путь обрывается.
        for ($node = $category; null !== $node && $node->getCompany() === $category->getCompany() && !isset($path[(string) $node->getId()]); $node = $node->getParent()) {
            $path[(string) $node->getId()] = $node->getName();
        }

        return array_reverse(array_values($path));
    }

    /**
     * Код банка BankSync (alfa) — выписка; file, telegram, mcp — не банк; выписка 1С пишет externalId без importSource.
     *
     * @return array{label: string, from_bank: bool}
     */
    private static function source(CashTransaction $tx): array
    {
        $source = $tx->getImportSource();
        if (null === $source) {
            $fromBank = null !== $tx->getExternalId();

            return ['label' => $fromBank ? 'Банковская выписка (1С)' : 'Вручную', 'from_bank' => $fromBank];
        }
        if (isset(self::IMPORT_SOURCES[$source])) {
            return ['label' => self::IMPORT_SOURCES[$source], 'from_bank' => false];
        }

        return ['label' => 'alfa' === $source ? 'Банковская выписка (Альфа-Банк)' : 'Банковская выписка', 'from_bank' => true];
    }
}
