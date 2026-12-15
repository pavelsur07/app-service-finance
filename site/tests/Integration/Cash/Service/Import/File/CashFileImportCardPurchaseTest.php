<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\Import\File;

use App\Cash\Application\Service\Import\File\CashFileDescriptionPlan;
use App\Cash\Entity\Import\CashFileImportJob;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Infrastructure\Import\File\CashFileStorage;
use App\Company\Entity\Company;
use App\Tests\Builders\Company\CounterpartyBuilder;
use Ramsey\Uuid\Uuid;

/**
 * Оплата картой в файле: в колонке контрагента стоит банк, контрагентом операции он не становится.
 */
final class CashFileImportCardPurchaseTest extends CashFileImportTestCase
{
    private const CARD_PURPOSE = 'Отражение операции оплаты по карте номер 2200...5448 PYATEROCHKA 23550 Krasnodar RUS. Договор 5012345678';

    public function testBankNamedInCardPurchaseRowIsNotAssigned(): void
    {
        $jobId = (string) $this->queueCsvImport([
            ['date' => '01.09.2026', 'amount' => '1001,00', 'description' => self::CARD_PURPOSE, 'counterparty' => 'АО ТБанк'],
            ['date' => '01.09.2026', 'amount' => '1002,00', 'description' => self::CARD_PURPOSE, 'counterparty' => 'ООО Пятерочка'],
            ['date' => '01.09.2026', 'amount' => '1003,00', 'description' => 'Комиссия за обслуживание карты', 'counterparty' => 'АО ТБанк'],
        ])->getId();

        $this->handle($jobId);

        $job = $this->reloadJob($jobId);
        self::assertSame(CashFileImportJob::STATUS_DONE, $job->getStatus(), (string) $job->getErrorMessage());
        $names = $this->counterpartyNamesByAmount();
        self::assertNull($names['1001.00'], 'оплата картой, в колонке банк — без контрагента');
        self::assertStringContainsStringIgnoringCase('Пятерочка', (string) $names['1002.00'], 'оплата картой, в колонке продавец — продавец сохраняется');
        self::assertStringContainsStringIgnoringCase('ТБанк', (string) $names['1003.00'], 'комиссия банка остаётся на банке');
    }

    public function testCardPurchaseEvidenceSurvivesARepeatedFile(): void
    {
        $rows = [['date' => '01.09.2026', 'amount' => '-1001,00', 'description' => self::CARD_PURPOSE, 'counterparty' => 'АО ТБанк']];
        $this->handle((string) $this->queueCsvImport($rows)->getId());
        $this->handle((string) $this->queueCsvImport($rows)->getId());

        $transactions = $this->em->getRepository(CashTransaction::class)->findBy(['company' => $this->company]);
        self::assertCount(1, $transactions);
        $transaction = $transactions[0];
        self::assertInstanceOf(CashTransaction::class, $transaction);
        self::assertSame('PURCHASE', $transaction->getCardPayment()['kind'] ?? null);
        self::assertSame('PYATEROCHKA 23550 Krasnodar', $transaction->getCardPayment()['merchant'] ?? null);
        self::assertNull($transaction->getCounterparty());
    }

    /**
     * Банк из колонки файла не сравнивается с продавцом, которого операции назначило правило или человек:
     * иначе каждая такая строка при повторной загрузке становится конфликтом «Отличается контрагент».
     */
    public function testRepeatedFileDoesNotConflictAfterMerchantIsAssigned(): void
    {
        $rows = [['date' => '01.09.2026', 'amount' => '1001,00', 'description' => self::CARD_PURPOSE, 'counterparty' => 'АО ТБанк']];
        $this->handle((string) $this->queueCsvImport($rows)->getId());
        $company = $this->em->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);
        $merchant = CounterpartyBuilder::aCounterparty()
            ->withId(Uuid::uuid4()->toString())
            ->withCompany($company)
            ->withName('ООО Пятерочка')
            ->build();
        $transaction = $this->em->getRepository(CashTransaction::class)->findOneBy(['company' => $company]);
        self::assertInstanceOf(CashTransaction::class, $transaction);
        $transaction->setCounterparty($merchant);
        $this->em->persist($merchant);
        $this->em->flush();

        $job = $this->queueCsvImport($rows);
        /** @var CashFileDescriptionPlan $plans */
        $plans = self::getContainer()->get(CashFileDescriptionPlan::class);
        /** @var CashFileStorage $files */
        $files = self::getContainer()->get(CashFileStorage::class);
        $plan = $files->withJobFile($job, fn (string $path): array => $plans->build($path, $job->getMoneyAccount(), $job->getMapping(), $job->getFileHash(), null));

        $row = array_values($plan['rows'])[0];
        self::assertSame('unchanged', $row['action'], $row['reason']);
        self::assertSame($transaction->getId(), $row['transactionId']);
    }

    /** @return array<string, ?string> сумма операции => название контрагента */
    private function counterpartyNamesByAmount(): array
    {
        /** @var array<string, ?string> $names */
        $names = $this->em->getConnection()->fetchAllKeyValue(
            'SELECT t.amount, c.name FROM cash_transaction t LEFT JOIN counterparty c ON c.id = t.counterparty_id
             WHERE t.company_id = :companyId ORDER BY t.amount',
            ['companyId' => $this->company->getId()],
        );

        return $names;
    }
}
