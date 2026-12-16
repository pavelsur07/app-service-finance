<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Cash\Application\DTO\FxRateTable;
use App\Cash\Facade\CashFacade;
use App\Finance\Application\DTO\DocumentRubRates;
use App\Finance\DTO\DocumentForeignOperationDTO;
use App\Finance\DTO\DocumentListTotalsDTO;
use App\Finance\Entity\Document;
use App\Finance\Enum\PlNature;

/**
 * Курсы ЦБ РФ для документов ОПиУ с валютным основанием — одним запросом на набор документов;
 * если валютных нет, запроса нет.
 */
final readonly class DocumentRubValuation
{
    public function __construct(private CashFacade $cashFacade)
    {
    }

    /**
     * @param iterable<Document> $documents
     */
    public function forDocuments(iterable $documents): DocumentRubRates
    {
        $payments = [];
        foreach ($documents as $document) {
            $transaction = $document->getCashTransaction();
            if (null !== $transaction && DocumentRubRates::isForeign($document)) {
                $payments[] = ['currency' => $transaction->getCurrency(), 'paidOn' => $transaction->getOccurredAt()];
            }
        }

        return $this->forPayments($payments);
    }

    /**
     * @param list<array{currency: string, paidOn: \DateTimeImmutable}> $payments платежи в иностранной валюте
     */
    public function forPayments(array $payments): DocumentRubRates
    {
        if ([] === $payments) {
            return new DocumentRubRates(new FxRateTable([]));
        }
        $days = array_column($payments, 'paidOn');

        return new DocumentRubRates($this->cashFacade->getFxRateTable(
            array_values(array_unique(array_column($payments, 'currency'))),
            min($days),
            max($days),
        ));
    }

    /**
     * Добавляет в рублёвый итог списка валютные операции той же выборки.
     *
     * @param list<DocumentForeignOperationDTO> $operations
     */
    public function addForeign(DocumentListTotalsDTO $totals, array $operations): DocumentListTotalsDTO
    {
        $rates = $this->forPayments(array_map(
            static fn (DocumentForeignOperationDTO $operation): array => ['currency' => $operation->currency, 'paidOn' => $operation->paidOn],
            $operations,
        ));
        $sums = [PlNature::INCOME->value => '0.00', PlNature::EXPENSE->value => '0.00'];
        $hasUnconverted = false;
        foreach ($operations as $operation) {
            $rub = $rates->convert($operation->currency, $operation->paidOn, $operation->amount);
            if (null === $rub) {
                $hasUnconverted = true;
                continue;
            }
            $sums[$operation->nature->value] = bcadd($sums[$operation->nature->value], $rub, 2);
        }

        return $totals->withForeignInRub($sums[PlNature::INCOME->value], $sums[PlNature::EXPENSE->value], $hasUnconverted);
    }
}
