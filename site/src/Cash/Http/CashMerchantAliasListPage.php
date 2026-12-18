<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\Service\AutoRule\CashMerchantAliases;
use App\Cash\Exception\CashAutoRuleNotFoundException;
use App\Cash\Infrastructure\Repository\CashMerchantAliasRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Facade\CounterpartyFacade;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use Ramsey\Uuid\Uuid;

/** Привязки продавцов для HTML-страницы и JSON API: 25 на страницу, страница вне диапазона нормализуется. */
final readonly class CashMerchantAliasListPage
{
    public const PER_PAGE = 25;

    public function __construct(
        private CashMerchantAliasRepository $repository,
        private CashMerchantAliases $aliases,
        private CounterpartyFacade $counterparties,
        private CashTransactionRepository $transactions,
    ) {
    }

    public function build(string $companyId, int $page): CashMerchantAliasListView
    {
        $pager = new Pagerfanta(new ArrayAdapter($this->repository->listForCompany($companyId)));
        $pager->setNormalizeOutOfRangePages(true)
            ->setMaxPerPage(self::PER_PAGE)
            ->setCurrentPage(max(1, $page));
        $rows = iterator_to_array($pager, false);
        $activeCounts = [];
        foreach ($rows as $row) {
            $activeCounts[$row['normalized_name']] ??= \count($this->aliases->candidates($companyId, $row['display_name']));
        }

        return new CashMerchantAliasListView(
            $pager,
            $rows,
            $this->counterparties->getLabelsByIds($companyId, array_column($rows, 'counterparty_id')),
            $activeCounts,
        );
    }

    /** Название продавца из карточного платежа операции (`?transaction=` из карточки операции). */
    public function merchantOf(string $companyId, string $transactionId): string
    {
        $source = Uuid::isValid($transactionId) ? ($this->transactions->findActiveByIdsAndCompanyId([$transactionId], $companyId)[0] ?? null) : null;
        if (null === $source) {
            throw new CashAutoRuleNotFoundException('Операция не найдена.');
        }

        return (string) ($source->getCardPayment()['merchant'] ?? '');
    }
}
