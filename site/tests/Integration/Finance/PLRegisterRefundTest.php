<?php

declare(strict_types=1);

namespace App\Tests\Integration\Finance;

use App\Analytics\Application\Widget\TopPnlWidgetBuilder;
use App\Analytics\Domain\Period;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Transaction\UpdateCashTransactionAction;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Exception\FinancePeriodLockedException;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Finance\Application\Service\DocumentRubValuation;
use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\DTO\DocumentListDTO;
use App\Finance\Entity\Document;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\PLFlow;
use App\Finance\Repository\DocumentOperationRepository;
use App\Finance\Repository\DocumentRepository;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Возврат уменьшает расход (или доход), а не прибавляется к нему. На проде возврат хостинга
 * 1 990 ₽ от 24.11.2026 увеличивал расходы месяца.
 */
final class PLRegisterRefundTest extends IntegrationTestCase
{
    use DocumentListFixturesTrait;

    private const DAY = '2026-11-24';

    private Company $company;
    private ProjectDirection $project;
    private PLCategory $hosting;
    private PLCategory $revenue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->persistCompany(73);
        $this->project = $this->persistProject($this->company, 'Основной');
        $this->hosting = $this->persistCategory($this->company, 'Хостинг', PLFlow::EXPENSE);
        $this->revenue = $this->persistCategory($this->company, 'Выручка', PLFlow::INCOME);
        foreach (['2026-11-14' => '82.5143', '2026-11-19' => '82.2281'] as $date => $rate) {
            $this->connection->insert('fx_rate', ['currency' => 'USD', 'rate_date' => $date, 'rate' => $rate]);
        }
    }

    public function testRefundsReduceExpenseAndIncomeInRegisterAndTotals(): void
    {
        $this->persistDocument('PAY', project: $this->project, operations: [[$this->hosting, '5000.00']], currency: 'RUB', date: self::DAY);
        $this->persistDocument('BACK', project: $this->project, operations: [[$this->hosting, '1990.00']], currency: 'RUB', date: self::DAY, direction: CashDirection::INFLOW);
        $this->persistDocument('SALE', project: $this->project, operations: [[$this->revenue, '900.00']], currency: 'RUB', date: self::DAY);
        $this->persistDocument('SALE-BACK', project: $this->project, operations: [[$this->revenue, '100.00']], currency: 'RUB', date: self::DAY, direction: CashDirection::OUTFLOW);

        $this->assertRegisterAndTotals('800.00', '3010.00');
    }

    public function testForeignRefundIsConvertedAtTheRateOfTheRefundDate(): void
    {
        $this->persistDocument('PAY', project: $this->project, operations: [[$this->hosting, '100.00']], currency: 'USD', date: self::DAY, paidOn: '2026-11-15');
        $this->persistDocument('BACK', project: $this->project, operations: [[$this->hosting, '40.00']], currency: 'USD', date: self::DAY, paidOn: '2026-11-20', direction: CashDirection::INFLOW);

        // 100 × 82.5143 − 40 × 82.2281 = 8251.43 − 3289.12
        $this->assertRegisterAndTotals('0.00', '4962.31');
    }

    public function testExpenseWithheldFromAReceiptIsStillAnExpense(): void
    {
        // Пришло 80: выручка 100 минус удержанная комиссия 20 — это расход, а не возврат.
        $this->persistDocument('NET', project: $this->project, operations: [[$this->revenue, '100.00'], [$this->hosting, '-20.00']], currency: 'RUB', date: self::DAY);

        $this->assertRegisterAndTotals('100.00', '20.00');
    }

    public function testChangingFlowCannotCreateStandaloneReversalForOtherType(): void
    {
        $document = $this->persistDocument('OTHER', project: $this->project, operations: [[$this->hosting, '1990.00']], currency: 'RUB', date: self::DAY);
        $document->setType(\App\Finance\Enum\DocumentType::OTHER);
        $this->em->flush();
        $this->hosting->setFlow(PLFlow::INCOME);
        $this->expectException(\App\Finance\Exception\PLCategoryFlowChangeException::class);
        self::getContainer()->get(\App\Finance\Application\SavePLCategoryAction::class)($this->hosting, PLFlow::EXPENSE);
    }

    public function testChangingThePaymentDirectionCannotCreateStandaloneReversal(): void
    {
        $document = $this->persistDocument('PAY', project: $this->project, operations: [[$this->hosting, '1990.00']], currency: 'RUB', date: self::DAY);
        $this->assertRegisterAndTotals('0.00', '1990.00');

        try {
            $this->receiveInstead($document);
            self::fail('Смена направления создала одиночное сторно.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('сторно', $e->getMessage());
        }

        self::assertSame(['0.00', '1990.00'], $this->register());
    }

    public function testOnlyActiveDocumentsOfAClosedPeriodForbidTheChange(): void
    {
        $document = $this->persistDocument('DRAFT', project: $this->project, operations: [[$this->hosting, '1990.00']], currency: 'RUB', date: '2026-10-31', paidOn: self::DAY);
        $document->setStatus(DocumentStatus::DRAFT);
        $this->company->setFinanceLockBefore(new \DateTimeImmutable('2026-11-01'));
        $this->em->flush();

        $this->receiveInstead($document);
        self::assertSame(CashDirection::INFLOW, $document->getCashTransaction()?->getDirection(), 'Черновик в ОПиУ не входит и правке не мешает.');

        $document->setStatus(DocumentStatus::ACTIVE);
        $this->em->flush();
        $this->expectException(FinancePeriodLockedException::class);
        $this->receiveInstead($document, CashDirection::OUTFLOW);
    }

    private function receiveInstead(Document $document, CashDirection $direction = CashDirection::INFLOW): void
    {
        $transaction = $document->getCashTransaction();
        self::assertInstanceOf(CashTransaction::class, $transaction);

        $dto = new CashTransactionDTO();
        $dto->companyId = (string) $this->company->getId();
        $dto->moneyAccountId = (string) $transaction->getMoneyAccount()->getId();
        $dto->direction = $direction;
        $dto->amount = $transaction->getAmount();
        $dto->currency = 'RUB';
        $dto->occurredAt = $transaction->getOccurredAt();
        (self::getContainer()->get(UpdateCashTransactionAction::class))($transaction, $dto);
    }

    public function testTopExpensesWidgetDoesNotTurnARefundIntoAnExpense(): void
    {
        // Виджет берёт статьи под корнем расходов.
        $root = $this->persistCategory($this->company, 'Расходы', PLFlow::EXPENSE)->setCode('EXPENSES');
        $rent = $this->persistCategory($this->company, 'Аренда', PLFlow::EXPENSE)->setParent($root);
        $this->hosting->setParent($root);
        $this->persistDocument('PAY', project: $this->project, operations: [[$rent, '500.00']], currency: 'RUB', date: self::DAY);
        $this->persistDocument('RENT-BACK', project: $this->project, operations: [[$rent, '70.00']], currency: 'RUB', date: '2026-11-23', direction: CashDirection::INFLOW);
        $this->persistDocument('BACK', project: $this->project, operations: [[$this->hosting, '1990.00']], currency: 'RUB', date: self::DAY, direction: CashDirection::INFLOW);
        $day = new \DateTimeImmutable(self::DAY);
        self::getContainer()->get(PLRegisterUpdater::class)->recalcRange($this->company, $day->modify('-1 day'), $day);

        /** @var array{items: list<array{category_name: string, sum: float, share: float, prev_sum: float}>} $widget */
        $widget = self::getContainer()->get(TopPnlWidgetBuilder::class)->build($this->company, new Period($day, $day));

        self::assertSame([['Аренда', 500.0, 1.0, -70.0]], array_map(static fn (array $item): array => [$item['category_name'], $item['sum'], $item['share'], $item['prev_sum']], $widget['items']));
    }

    private function assertRegisterAndTotals(string $income, string $expense): void
    {
        $day = new \DateTimeImmutable(self::DAY);
        self::getContainer()->get(PLRegisterUpdater::class)->recalcRange($this->company, $day, $day);
        self::assertSame([$income, $expense], $this->register(), 'Регистр');

        $companyId = (string) $this->company->getId();
        /** @var InputBag<string> $query */
        $query = new InputBag();
        $dto = DocumentListDTO::fromQuery($this->company, $query);
        $documents = self::getContainer()->get(DocumentRepository::class);
        $operations = self::getContainer()->get(DocumentOperationRepository::class);
        $valuation = self::getContainer()->get(DocumentRubValuation::class);

        $totals = $valuation->addForeign($documents->summarizeByCompany($companyId, $dto), $documents->listForeignOperations($companyId, $dto));
        self::assertSame([$income, $expense], [$totals->income, $totals->expense], 'Итог вкладки «Документы»');
        $totals = $valuation->addForeign($operations->summarizeForList($companyId, $dto), $operations->listForeignOperations($companyId, $dto));
        self::assertSame([$income, $expense], [$totals->income, $totals->expense], 'Итог вкладки «Операции»');
    }

    /**
     * @return array{string, string}
     */
    private function register(): array
    {
        /** @var array{income: string|null, expense: string|null} $row */
        $row = $this->connection->fetchAssociative(
            'SELECT SUM(amount_income)::text AS income, SUM(amount_expense)::text AS expense FROM pl_daily_totals WHERE company_id = ?',
            [$this->company->getId()],
        );

        return [$row['income'] ?? '', $row['expense'] ?? ''];
    }
}
