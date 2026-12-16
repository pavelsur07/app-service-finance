<?php

declare(strict_types=1);

namespace App\Tests\Integration\Finance;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Transaction\UpdateCashTransactionAction;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Finance\Application\Service\DocumentRubValuation;
use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\DTO\DocumentListDTO;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLFlow;
use App\Finance\Exception\DocumentFxRateMissingException;
use App\Finance\Repository\DocumentOperationRepository;
use App\Finance\Repository\DocumentRepository;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Документ ОПиУ из валютной операции ДДС входит в отчёт рублями по курсу ЦБ на дату оплаты.
 * На проде (ИП с долларовой картой, декабрь 2026) 100 $ попадали в расходы как 100 ₽.
 */
final class PLRegisterForeignCurrencyTest extends IntegrationTestCase
{
    use DocumentListFixturesTrait;

    private Company $company;
    private ProjectDirection $project;
    private PLCategory $subscriptions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->persistCompany(71);
        $this->project = $this->persistProject($this->company, 'Основной');
        $this->subscriptions = $this->persistCategory($this->company, 'Подписки', PLFlow::EXPENSE);
        foreach (['2026-11-14' => '82.5143', '2026-11-19' => '82.2281'] as $date => $rate) {
            $this->connection->insert('fx_rate', ['currency' => 'USD', 'rate_date' => $date, 'rate' => $rate]);
        }
    }

    public function testForeignExpenseIsConvertedAtTheRateInForceOnThePaymentDate(): void
    {
        // Документ относится к декабрю, оплата — воскресенье 15.11: месяц из документа, курс — субботний.
        $document = $this->persistDocument('USD', project: $this->project, operations: [[$this->subscriptions, '100.00']], currency: 'USD', date: '2026-12-01', paidOn: '2026-11-15');
        $this->persistDocument('RUB', project: $this->project, operations: [[$this->subscriptions, '10.00']], date: '2026-12-01');

        $this->updater()->updateForDocument($document);

        self::assertSame(['2026-12-01' => '8261.43'], $this->registerExpenses());
    }

    public function testEveryOperationIsRoundedToKopecks(): void
    {
        $document = $this->persistDocument('USD', project: $this->project, operations: [[$this->subscriptions, '14.80'], [$this->subscriptions, '0.01']], currency: 'USD', date: '2026-11-19', paidOn: '2026-11-19');

        $this->updater()->updateForDocument($document);

        // 14.80 × 82.2281 = 1216.97588 → 1216.98; 0.01 × 82.2281 = 0.822281 → 0.82
        self::assertSame(['2026-11-19' => '1217.80'], $this->registerExpenses());
    }

    public function testMissingRateIsAnErrorAndTheRegisterKeepsItsRows(): void
    {
        $document = $this->persistDocument('RUB', project: $this->project, operations: [[$this->subscriptions, '10.00']], date: '2026-11-19');
        $this->updater()->updateForDocument($document);
        $this->persistDocument('USD', project: $this->project, operations: [[$this->subscriptions, '5.00']], currency: 'USD', date: '2026-11-19', paidOn: '2026-11-13');

        try {
            $this->updater()->updateForDocument($document);
            self::fail('Без курса сумму нельзя учесть один к одному.');
        } catch (DocumentFxRateMissingException $e) {
            self::assertStringContainsString('USD на 13.11.2026', $e->getMessage());
        }

        self::assertSame(['2026-11-19' => '10.00'], $this->registerExpenses());
    }

    public function testChangingThePaymentDateRecalculatesTheRegisterOfItsDocuments(): void
    {
        $document = $this->persistDocument('USD', project: $this->project, operations: [[$this->subscriptions, '100.00']], currency: 'USD', date: '2026-11-19', paidOn: '2026-11-19');
        $this->updater()->updateForDocument($document);
        self::assertSame(['2026-11-19' => '8222.81'], $this->registerExpenses());
        $transaction = $document->getCashTransaction();
        self::assertInstanceOf(CashTransaction::class, $transaction);

        $dto = new CashTransactionDTO();
        $dto->companyId = (string) $this->company->getId();
        $dto->moneyAccountId = (string) $transaction->getMoneyAccount()->getId();
        $dto->direction = $transaction->getDirection();
        $dto->amount = $transaction->getAmount();
        $dto->currency = 'USD';
        $dto->occurredAt = new \DateTimeImmutable('2026-11-17');
        (self::getContainer()->get(UpdateCashTransactionAction::class))($transaction, $dto);

        self::assertSame(['2026-11-19' => '8251.43'], $this->registerExpenses(), 'Курс — на новую дату оплаты, день ОПиУ — из документа.');
    }

    public function testListTotalsAreInRublesIncludingForeignDocuments(): void
    {
        $this->persistDocument('RUB', project: $this->project, operations: [[$this->subscriptions, '10.00']], date: '2026-11-19');
        $this->persistDocument('USD', project: $this->project, operations: [[$this->subscriptions, '100.00']], currency: 'USD', date: '2026-11-19', paidOn: '2026-11-19');
        $otherCompany = $this->persistCompany(72);
        $this->persistDocument('USD-OTHER', company: $otherCompany, operations: [[$this->persistCategory($otherCompany, 'Чужие подписки', PLFlow::EXPENSE), '1.00']], currency: 'USD', date: '2026-11-19', paidOn: '2026-11-19');
        $companyId = (string) $this->company->getId();
        /** @var InputBag<string> $query */
        $query = new InputBag(['dateFrom' => '2026-11-01', 'dateTo' => '2026-11-30']);
        $dto = DocumentListDTO::fromQuery($this->company, $query);
        $valuation = self::getContainer()->get(DocumentRubValuation::class);
        $documents = self::getContainer()->get(DocumentRepository::class);
        $operations = self::getContainer()->get(DocumentOperationRepository::class);

        foreach ([
            $valuation->addForeign($documents->summarizeByCompany($companyId, $dto), $documents->listForeignOperations($companyId, $dto)),
            $valuation->addForeign($operations->summarizeForList($companyId, $dto), $operations->listForeignOperations($companyId, $dto)),
        ] as $totals) {
            self::assertSame('8232.81', $totals->expense);
            self::assertSame('-8232.81', $totals->result);
            self::assertFalse($totals->hasUnconverted);
            self::assertSame('100.00', $totals->others()[0]->expense, 'Сумма в валюте остаётся справочно.');
        }
    }

    public function testListTotalsTellWhenARateIsMissing(): void
    {
        $this->persistDocument('USD', project: $this->project, operations: [[$this->subscriptions, '100.00']], currency: 'USD', date: '2026-11-19', paidOn: '2026-11-13');
        $companyId = (string) $this->company->getId();
        /** @var InputBag<string> $query */
        $query = new InputBag();
        $dto = DocumentListDTO::fromQuery($this->company, $query);
        $documents = self::getContainer()->get(DocumentRepository::class);

        $totals = self::getContainer()->get(DocumentRubValuation::class)
            ->addForeign($documents->summarizeByCompany($companyId, $dto), $documents->listForeignOperations($companyId, $dto));

        self::assertSame('0.00', $totals->expense);
        self::assertTrue($totals->hasUnconverted);
    }

    private function updater(): PLRegisterUpdater
    {
        return self::getContainer()->get(PLRegisterUpdater::class);
    }

    /**
     * @return array<string, string>
     */
    private function registerExpenses(): array
    {
        /** @var array<string, string> $rows */
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT date::text, SUM(amount_expense)::text FROM pl_daily_totals WHERE company_id = :company GROUP BY date ORDER BY date',
            ['company' => $this->company->getId()],
        );

        return $rows;
    }
}
