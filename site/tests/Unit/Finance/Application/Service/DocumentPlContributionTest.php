<?php

declare(strict_types=1);

namespace App\Tests\Unit\Finance\Application\Service;

use App\Cash\Application\DTO\FxRateTable;
use App\Cash\Enum\Transaction\CashDirection;
use App\Finance\Application\DTO\DocumentRubRates;
use App\Finance\Application\Service\DocumentPlContribution;
use App\Finance\Application\Service\PlNatureResolver;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class DocumentPlContributionTest extends TestCase
{
    public function testPlainDocumentTakesModulusOfEachOperationByCategoryFlow(): void
    {
        $document = $this->document(DocumentType::OTHER, [
            ['INCOME', '91079.35'],
            ['EXPENSE', '1820.00'],
            [null, '500.00'],
        ]);

        $result = $this->service()->forDocument($document, $this->rates());

        self::assertSame('91079.35', $result['income']);
        self::assertSame('1820.00', $result['expense']);
        self::assertSame('89259.35', $result['result']);
        self::assertSame('RUB', $result['currency']);
        self::assertCount(2, $result['operations'], 'Операция без статьи в итог не входит.');
    }

    public function testNoneFlowCategoryFollowsAmountSign(): void
    {
        $result = $this->service()->forDocument($this->document(DocumentType::OTHER, [['NONE', '700.00'], ['NONE', '-30.00'], ['NONE', '0.00']]), $this->rates());

        self::assertSame('700.00', $result['income']);
        self::assertSame('30.00', $result['expense']);
        self::assertCount(2, $result['operations'], 'Нулевая операция без flow не имеет природы.');
    }

    public function testMarketplaceNetsChargeAndStornoWithinCategory(): void
    {
        $document = $this->document(DocumentType::MARKETPLACE_PL, [
            ['EXPENSE', '-100.00'],
            ['EXPENSE', '20.00'],
            ['INCOME', '500.00'],
        ]);

        $result = $this->service()->forDocument($document, $this->rates());

        self::assertSame('500.00', $result['income']);
        self::assertSame('80.00', $result['expense']);
        // Строки операций складываются в итог: списание 100, сторно −20.
        $expense = array_values(array_filter($result['operations'], static fn (array $op): bool => 'EXPENSE' === $op['nature']));
        self::assertSame(['100.00', '-20.00'], array_column($expense, 'amount'));
    }

    public function testMarketplaceStornoExceedingChargesGivesNegativeExpense(): void
    {
        // Регрессия 23.11: сторно больше начислений — расход статьи отрицательный, а не доход.
        $result = $this->service()->forDocument($this->document(DocumentType::MARKETPLACE_PL, [
            ['EXPENSE', '-400.00'],
            ['EXPENSE', '-100.00'],
            ['EXPENSE', '1000.00'],
        ]), $this->rates());

        self::assertSame('0.00', $result['income']);
        self::assertSame('-500.00', $result['expense']);
        self::assertSame('500.00', $result['result']);
        self::assertSame(['400.00', '100.00', '-1000.00'], array_column(array_values($result['operations']), 'amount'));
    }

    public function testMarketplaceClawbackOnIncomeCategoryGivesNegativeIncome(): void
    {
        // Маркетплейс забрал компенсацию (−X на статье дохода): доход отрицательный, а не +X.
        $result = $this->service()->forDocument($this->document(DocumentType::MARKETPLACE_PL, [['INCOME', '-1800.00']]), $this->rates());

        self::assertSame('-1800.00', $result['income']);
        self::assertSame('0.00', $result['expense']);
        self::assertSame('-1800.00', array_values($result['operations'])[0]['amount']);
    }

    public function testListedOperationOfPlainDocumentTakesModulus(): void
    {
        $operations = $this->document(DocumentType::OTHER, [['EXPENSE', '-30.00'], ['NONE', '-5.00'], [null, '9.00'], ['NONE', '0.00']])->getOperations()->toArray();
        $service = $this->service();

        self::assertSame(['nature' => 'EXPENSE', 'amount' => '30.00', 'currency' => 'RUB', 'foreign' => null, 'refund' => false], $service->forOperation($operations[0], $this->rates()));
        self::assertSame(['nature' => 'EXPENSE', 'amount' => '5.00', 'currency' => 'RUB', 'foreign' => null, 'refund' => false], $service->forOperation($operations[1], $this->rates()));
        self::assertNull($service->forOperation($operations[2], $this->rates()), 'Без статьи — не в итоге.');
        self::assertNull($service->forOperation($operations[3], $this->rates()), 'Нулевая операция без flow не имеет природы.');
    }

    public function testListedMarketplaceOperationTakesItsOwnSignBySide(): void
    {
        $document = $this->document(DocumentType::MARKETPLACE_PL, [['EXPENSE', '-100.00'], ['EXPENSE', '20.00'], ['INCOME', '-5.00']]);
        [$charge, $storno, $clawback] = $document->getOperations()->toArray();
        $service = $this->service();

        // Значение строки уже в знаке отчёта: расход — с обратным знаком, доход — как есть.
        self::assertSame('100.00', $service->forOperation($charge, $this->rates())['amount'] ?? null);
        self::assertSame('-20.00', $service->forOperation($storno, $this->rates())['amount'] ?? null);
        self::assertSame('-5.00', $service->forOperation($clawback, $this->rates())['amount'] ?? null);
    }

    public function testForeignDocumentIsInRublesWithThePaidAmountAndRateAside(): void
    {
        $document = $this->document(DocumentType::CASHFLOW_EXPENSE, [['EXPENSE', '0.02'], ['EXPENSE', '0.02'], [null, '5.00']]);
        $this->payInDollars($document);

        $result = $this->service()->forDocument($document, $this->rates());

        self::assertSame('3.28', $result['expense'], 'Сумма округлённых операций, как в регистре.');
        self::assertSame('-3.28', $result['result']);
        self::assertSame('RUB', $result['currency']);
        self::assertSame(['currency' => 'USD', 'amount' => '-0.04', 'rate' => '82.2281'], $result['foreign']);
    }

    public function testForeignDocumentWithoutRateStaysInItsCurrency(): void
    {
        $document = $this->document(DocumentType::CASHFLOW_EXPENSE, [['EXPENSE', '14.80']]);
        $this->payInDollars($document);

        $result = $this->service()->forDocument($document, new DocumentRubRates(new FxRateTable([])));

        self::assertSame('14.80', $result['expense']);
        self::assertSame('USD', $result['currency'], 'Доллары не подписываются рублями.');
        self::assertSame(['currency' => 'USD', 'amount' => '-14.80', 'rate' => null], $result['foreign']);
    }

    public function testRefundIsSubtractedAndWithholdingIsNot(): void
    {
        $document = $this->document(DocumentType::CASHFLOW_EXPENSE, [['EXPENSE', '40.00'], ['EXPENSE', '-5.00'], ['INCOME', '100.00'], ['NONE', '7.00']]);
        $document->setCashTransaction(CashTransactionBuilder::aCashTransaction()->forCompany($document->getCompany())->withDirection(CashDirection::INFLOW)->build());

        $result = $this->service()->forDocument($document, $this->rates());

        self::assertSame('-35.00', $result['expense'], 'Возврат −40, удержание из поступления +5.');
        self::assertSame('107.00', $result['income']);
        self::assertSame([true, false, false, false], $document->getOperations()->map(DocumentPlContribution::isRefund(...))->toArray());
    }

    private function payInDollars(Document $document): void
    {
        $document->setCashTransaction(
            CashTransactionBuilder::aCashTransaction()
                ->forCompany($document->getCompany())
                ->withCurrency('USD')
                ->withOccurredAt(new \DateTimeImmutable('2026-11-21'))
                ->build(),
        );
    }

    private function rates(): DocumentRubRates
    {
        return new DocumentRubRates(new FxRateTable(['USD' => ['2026-11-19' => '82.2281']]));
    }

    /**
     * @param list<array{0: 'INCOME'|'EXPENSE'|'NONE'|null, 1: string}> $operations
     */
    private function document(DocumentType $type, array $operations): Document
    {
        $company = CompanyBuilder::aCompany()->build();
        $document = new Document(Uuid::uuid4()->toString(), $company);
        $document->setType($type);
        /** @var array<string, PLCategory> $categories */
        $categories = [];
        foreach ($operations as [$flow, $amount]) {
            $operation = new DocumentOperation();
            if (null !== $flow) {
                $categories[$flow] ??= PLCategoryBuilder::aPLCategory()
                    ->withId(Uuid::uuid4()->toString())
                    ->forCompany($company)
                    ->withName($flow)
                    ->withFlow(PLFlow::from($flow))
                    ->build();
                $operation->setCategory($categories[$flow]);
            }
            $operation->setAmount($amount);
            $document->addOperation($operation);
        }

        return $document;
    }

    private function service(): DocumentPlContribution
    {
        return new DocumentPlContribution(new PlNatureResolver());
    }
}
