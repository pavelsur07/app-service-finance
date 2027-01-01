<?php

declare(strict_types=1);

namespace App\Tests\Integration\Finance;

use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Company\Enum\BusinessProfile;
use App\Finance\Application\Action\EnsureDefaultPLTreeAction;
use App\Finance\Application\DTO\AccrualDocument;
use App\Finance\Application\DTO\AccrualLine;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use App\Finance\Facade\FinanceFacade;
use App\Tests\Support\Kernel\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Документы ОПиУ как начисления: знак, как в регистре, и участие в прибыли по формулам самой компании. */
final class AccrualDocumentsTest extends IntegrationTestCase
{
    use DocumentListFixturesTrait;

    private Company $company;
    private ProjectDirection $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->persistCompany(81);
        $this->project = $this->persistProject($this->company, 'Основной');
    }

    #[DataProvider('profiles')]
    public function testProfitLinesRepeatNetProfitAndDistribution(BusinessProfile $profile): void
    {
        $this->tree($profile);
        $outside = [];
        /** @var PLCategory $category */
        foreach ($this->em->getRepository(PLCategory::class)->findBy(['company' => $this->company, 'type' => 'LEAF_INPUT']) as $category) {
            $this->persistDocument((string) $category->getCode(), project: $this->project, operations: [[$category, '10.00']]);
        }
        foreach ($this->documents() as $document) {
            foreach ($document->lines as $line) {
                if (!$line->inProfit) {
                    $outside[] = $line->categoryCode;
                }
            }
        }
        sort($outside);

        self::assertSame(BusinessProfile::MARKETPLACE === $profile ? ['REV_SPP_RETURNS', 'REV_SPP_SALES'] : [], $outside);
    }

    /** @return iterable<string, array{BusinessProfile}> */
    public static function profiles(): iterable
    {
        yield 'маркетплейсы' => [BusinessProfile::MARKETPLACE];
        yield 'базовый' => [BusinessProfile::UNIVERSAL];
    }

    public function testSignFollowsTheRegister(): void
    {
        $this->tree(BusinessProfile::UNIVERSAL);
        $rent = $this->category('OVERHEAD_PROD_RENT');
        $sales = $this->category('REV_SALES');
        $this->persistDocument('RENT', project: $this->project, operations: [[$rent, '100.00']], date: '2026-10-01');
        $this->persistDocument('SALE', project: $this->project, operations: [[$sales, '900.00']], date: '2026-10-02');
        $this->persistDocument('RENT-BACK', project: $this->project, operations: [[$rent, '30.00']], currency: 'RUB', date: '2026-10-03', direction: CashDirection::INFLOW);
        $this->persistDocument('MP', project: $this->project, operations: [[$sales, '500.00'], [$rent, '-40.00'], [$rent, '15.00']], type: DocumentType::MARKETPLACE_PL, date: '2026-10-04');

        $effects = array_map(static fn (AccrualDocument $document): array => array_map(static fn (AccrualLine $line): string => $line->effect, $document->lines), $this->documents());
        sort($effects[3]);

        self::assertSame([['-100.00'], ['900.00'], ['30.00'], ['-40.00', '15.00', '500.00']], $effects);
    }

    public function testCostOfGoodsIsMarked(): void
    {
        $this->tree(BusinessProfile::UNIVERSAL);
        $this->persistDocument('COGS', project: $this->project, operations: [[$this->category('COGS_PRODUCT_REV'), '10.00'], [$this->category('COGS_DELIVERY'), '5.00']]);

        $marked = [];
        foreach ($this->documents()[0]->lines as $line) {
            $marked[(string) $line->categoryCode] = $line->costOfGoods;
        }
        ksort($marked);

        self::assertSame(['COGS_DELIVERY' => false, 'COGS_PRODUCT_REV' => true], $marked);
    }

    public function testOnlyActiveDocumentsOfTheCompanyInsideThePeriod(): void
    {
        $this->tree(BusinessProfile::UNIVERSAL);
        $rent = $this->category('OVERHEAD_PROD_RENT');
        $kept = $this->persistDocument('KEEP', project: $this->project, operations: [[$rent, '1.00']], date: '2026-10-31');
        $this->persistDocument('LATE', project: $this->project, operations: [[$rent, '1.00']], date: '2026-11-01');
        $this->persistDocument('DRAFT', project: $this->project, operations: [[$rent, '1.00']])->setStatus(DocumentStatus::DRAFT);
        $this->em->flush();
        $other = $this->persistCompany(82);
        $foreign = $this->persistDocument('OTHER', company: $other);

        self::assertSame([$kept->getId()], array_column($this->documents('2026-10-31'), 'id'));
        self::assertSame([], $this->facade()->accrualDocuments((string) $this->company->getId(), '2026-10-01', '2026-10-31', [(string) $foreign->getId()]));
    }

    public function testUnusableDocumentKeepsItsReason(): void
    {
        $this->tree(BusinessProfile::UNIVERSAL);
        $rent = $this->category('OVERHEAD_PROD_RENT');
        $this->persistDocument('NO-CATEGORY', project: $this->project, operations: [[null, '1.00']], date: '2026-10-01');
        $this->persistDocument('USD', project: $this->project, operations: [[$rent, '1.00']], currency: 'USD', date: '2026-10-02');
        $this->persistDocument('NO-PROJECT', operations: [[$rent, '1.00']], date: '2026-10-03');

        self::assertSame(['Укажите статью ОПиУ в каждой строке документа.', null, 'Укажите проект документа ОПиУ.'], array_column($this->documents(), 'issue'));
        self::assertStringContainsString('валютной оплате: проведите его вручную', (string) $this->documents()[1]->manual);
    }

    public function testDealAmountSkipsIncompleteLinesAndCostAloneIsNotManual(): void
    {
        $this->tree(BusinessProfile::MARKETPLACE);
        $deal = $this->persistDocument('DEAL', project: $this->project, operations: [[$this->category('REV_NOT_SPP'), '900.00'], [null, '5.00']], date: '2026-10-01');
        $cost = $this->persistDocument('COST', project: $this->project, operations: [[$this->category('COGS_PRODUCT_REV'), '400.00']], date: '2026-10-02');
        $deal->setSource(\App\Finance\Enum\PLDocumentSource::DEALS);
        $cost->setSource(\App\Finance\Enum\PLDocumentSource::DEALS);
        $this->em->flush();
        [$first, $second] = $this->documents();

        self::assertSame(['Реализация по сделке проводится вручную.', true, ['900.00'], null], [$first->manual, $first->partial, array_column($first->lines, 'effect'), $first->issue]);
        self::assertSame([null, false, null], [$second->manual, $second->partial, $second->issue]);
    }

    public function testForeignAmountIsShownInRublesWhenTheRateIsKnown(): void
    {
        $this->tree(BusinessProfile::UNIVERSAL);
        $this->connection->insert('fx_rate', ['currency' => 'USD', 'rate_date' => '2026-10-02', 'rate' => '80.000000']);
        $rent = $this->category('OVERHEAD_PROD_RENT');
        $this->persistDocument('PAID', project: $this->project, operations: [[$rent, '10.00']], currency: 'USD', date: '2026-10-02');
        $this->persistDocument('REFUND', project: $this->project, operations: [[$rent, '4.00']], currency: 'USD', date: '2026-10-03', paidOn: '2026-10-02', direction: CashDirection::INFLOW);
        [$paid, $refund] = $this->documents();

        self::assertSame(['-800.00', false], [$paid->lines[0]->effect, $paid->partial]);
        self::assertSame(['320.00', false], [$refund->lines[0]->effect, $refund->partial]);
    }

    public function testPagesContinueAfterTheLastDocument(): void
    {
        $this->tree(BusinessProfile::UNIVERSAL);
        $rent = $this->category('OVERHEAD_PROD_RENT');
        foreach (['2026-10-01', '2026-10-01', '2026-10-02'] as $number => $date) {
            $this->persistDocument((string) $number, project: $this->project, operations: [[$rent, '1.00'], [$rent, '2.00']], date: $date);
        }
        $companyId = (string) $this->company->getId();
        $first = $this->facade()->accrualDocuments($companyId, '2026-10-01', '2026-10-31', limit: 2);
        $second = $this->facade()->accrualDocuments($companyId, '2026-10-01', '2026-10-31', after: $first[1], limit: 2);

        self::assertCount(2, $first);
        self::assertSame(array_column($this->documents(), 'id'), array_column([...$first, ...$second], 'id'));
        self::assertCount(2, $first[0]->lines);
    }

    #[DataProvider('formulas')]
    public function testOnlyAnUnchangedSumIsAccrued(string $formula, bool $supported, string $weight = '1.0000'): void
    {
        $this->tree(BusinessProfile::UNIVERSAL);
        $rent = $this->category('OVERHEAD_PROD_RENT');
        $rent->setWeightInParent($weight);
        $this->category('NET_PROFIT')->setFormula($formula);
        $this->em->flush();
        $this->persistDocument('RENT', project: $this->project, operations: [[$rent, '100.00']], date: '2026-10-01');

        $document = $this->documents()[0];
        if ($supported) {
            self::assertNull($document->issue);
            self::assertNull($document->manual);
            self::assertTrue($document->lines[0]->inProfit);
        } else {
            self::assertStringContainsString('входит в прибыль не полной суммой', (string) $document->manual);
            self::assertTrue($document->partial);
            self::assertSame([], $document->lines);
        }
    }

    /** @return iterable<string, array{0: string, 1: bool, 2?: string}> */
    public static function formulas(): iterable
    {
        yield 'сумма' => ['EBITDA + BELOW_EBITDA_TOTAL', true];
        yield 'функция суммы' => ['SUM(EBITDA, BELOW_EBITDA_TOTAL)', true];
        yield 'множитель сократился' => ['EBITDA * 2 / 2', true];
        yield 'двойное отрицание' => ['BELOW_EBITDA_TOTAL - -EBITDA', true];
        yield 'постоянная и переменная отдельно' => ['EBITDA + 100 - FX_DIFFERENCE', true];
        yield 'множитель соседней статьи' => ['EBITDA + BELOW_EBITDA_TOTAL * 0.5', true];
        yield 'половина' => ['EBITDA * 0.5', false];
        yield 'дважды' => ['EBITDA + EBITDA', false];
        yield 'со знаком минус' => ['BELOW_EBITDA_TOTAL - EBITDA', false];
        yield 'ставка налога' => ['EBITDA - EBITDA * TAX_RATE / 100', false];
        yield 'условие' => ['IF(EBITDA > 0, EBITDA, 0)', false];
        yield 'вес в родителе' => ['EBITDA', false, '0.5000'];
    }

    public function testReadingReleasesOnlyWhatItLoaded(): void
    {
        $this->tree(BusinessProfile::UNIVERSAL);
        $rent = $this->category('OVERHEAD_PROD_RENT');
        $held = $this->persistDocument('HELD', project: $this->project, operations: [[$rent, '100.00']], date: '2026-10-01');
        $other = $this->persistDocument('OTHER', project: $this->project, operations: [[$rent, '50.00']], currency: 'RUB', date: '2026-10-02', paidOn: '2026-10-02');
        $this->em->detach($other);
        foreach ($other->getOperations() as $line) {
            $this->em->detach($line);
        }
        $payment = $other->getCashTransaction() ?? throw new \LogicException();
        $this->em->detach($payment);

        self::assertCount(2, $this->documents());
        self::assertTrue($this->em->contains($held));
        $uow = $this->em->getUnitOfWork();
        self::assertFalse($uow->tryGetById($other->getId(), $other::class));
        self::assertFalse($uow->tryGetById($payment->getId(), $payment::class));
        self::assertCount(1, $uow->getIdentityMap()[\App\Finance\Entity\DocumentOperation::class] ?? []);
    }

    public function testReadingKeepsLinesOfAHeldDocument(): void
    {
        $this->tree(BusinessProfile::UNIVERSAL);
        $id = $this->persistDocument('HELD', project: $this->project, operations: [[$this->category('OVERHEAD_PROD_RENT'), '100.00']], date: '2026-10-01')->getId();
        $this->em->clear();
        $held = $this->em->find(\App\Finance\Entity\Document::class, $id);
        self::assertNotNull($held);
        $this->company = $this->em->find(Company::class, $this->company->getId()) ?? $this->company;
        self::assertCount(1, $this->documents());
        $this->em->flush();

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM document_operations WHERE document_id=?', [$id]));
    }

    private function tree(BusinessProfile $profile): void
    {
        (self::getContainer()->get(EnsureDefaultPLTreeAction::class))((string) $this->company->getId(), profile: $profile);
    }

    private function category(string $code): PLCategory
    {
        $category = $this->em->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'code' => $code]);
        self::assertInstanceOf(PLCategory::class, $category);

        return $category;
    }

    /** @return list<AccrualDocument> */
    private function documents(string $to = '2026-12-31'): array
    {
        return $this->facade()->accrualDocuments((string) $this->company->getId(), '2026-10-01', $to);
    }

    private function facade(): FinanceFacade
    {
        return self::getContainer()->get(FinanceFacade::class);
    }
}
