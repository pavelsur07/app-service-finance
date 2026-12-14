<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Service\Import\File;

use App\Cash\Application\Service\CashTransactionResponsibilityCenterResolver;
use App\Cash\Application\Service\Import\File\CashFileImportService;
use App\Cash\Application\Service\Import\File\CashFileRowNormalizer;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Import\CashFileImportJob;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Service\Accounts\AccountBalanceService;
use App\Cash\Service\Import\ImportLogger;
use App\Company\Application\DTO\FinancialResponsibilityCenterProjectDTO;
use App\Company\Domain\Service\CounterpartyNameNormalizer;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Company\Facade\CounterpartyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Company\Repository\CounterpartyRepository;
use App\Shared\Service\Storage\LegacyXlsConverter;
use App\Shared\Service\Storage\ObjectStorageInterface;
use App\Shared\Service\Storage\TemporaryFileFactory;
use App\Shared\Service\Storage\TemporaryLocalFile;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class CashFileImportServiceTest extends TestCase
{
    public function testDedupeHashIsStableForSameInput(): void
    {
        $planner = new \App\Cash\Application\Service\Import\File\CashFileDuplicatePlanner(
            new \App\Cash\Application\Service\Import\File\CashFileNormalizedRows(
                new \App\Cash\Infrastructure\Import\File\FileTabularReader(new LegacyXlsConverter(new TemporaryFileFactory(), '/app')),
                new CashFileRowNormalizer(),
            ),
            $this->createMock(CashTransactionRepository::class),
        );

        $occurredAt = new \DateTimeImmutable('2025-12-01', new \DateTimeZone('UTC'));

        $hashOne = $planner->hash(
            'company-id',
            'account-id',
            $occurredAt,
            1000,
            'Назначение платежа'
        );
        $hashTwo = $planner->hash(
            'company-id',
            'account-id',
            $occurredAt,
            1000,
            'Назначение платежа'
        );

        self::assertSame($hashOne, $hashTwo);
    }

    public function testImportedFileTransactionReceivesSystemResponsibilityPair(): void
    {
        $company = new Company(Uuid::uuid4()->toString(), new User(Uuid::uuid4()->toString()));
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'Основной', 'RUB');
        $projectId = Uuid::uuid4()->toString();
        $centerId = Uuid::uuid4()->toString();
        $systemProject = new ProjectDirection($projectId, $company, 'Общий', ProjectDirection::CODE_GENERAL);
        $persistedTransactions = [];

        $objectStorage = $this->createMock(ObjectStorageInterface::class);
        $objectStorage
            ->method('exists')
            ->with('cash-file-imports/file-hash.csv')
            ->willReturn(true);
        $objectStorage
            ->method('readStream')
            ->with('cash-file-imports/file-hash.csv')
            ->willReturnCallback(static function () {
                $stream = fopen('php://memory', 'rb+');
                self::assertIsResource($stream);
                fwrite($stream, "Дата,Сумма,Описание\n2026-07-01,1000.00,Импорт\n");
                rewind($stream);

                return $stream;
            });

        $transactionRepository = $this->createMock(CashTransactionRepository::class);
        $transactionRepository
            ->method('countActiveByCompanyDedupeGroupedByDocNumber')
            ->willReturn([]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager
            ->method('getReference')
            ->with(ProjectDirection::class, $projectId)
            ->willReturn($systemProject);
        $entityManager
            ->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$persistedTransactions): void {
                if ($entity instanceof CashTransaction) {
                    $persistedTransactions[] = $entity;
                }
            });

        $accountBalanceService = $this->createMock(AccountBalanceService::class);
        $accountBalanceService
            ->expects(self::once())
            ->method('recalculateDailyRange');

        $service = new CashFileImportService(
            new \App\Cash\Application\Service\Import\File\CashFileNormalizedRows(new \App\Cash\Infrastructure\Import\File\FileTabularReader(new LegacyXlsConverter(new TemporaryFileFactory(), \dirname(__DIR__, 6))), new CashFileRowNormalizer()),
            new \App\Cash\Application\Service\Import\File\CashFileDuplicatePlanner(new \App\Cash\Application\Service\Import\File\CashFileNormalizedRows(new \App\Cash\Infrastructure\Import\File\FileTabularReader(new LegacyXlsConverter(new TemporaryFileFactory(), \dirname(__DIR__, 6))), new CashFileRowNormalizer()), $transactionRepository),
            new CounterpartyNameNormalizer(),
            new CounterpartyFacade($this->createMock(CounterpartyRepository::class), $this->createMock(EntityManagerInterface::class)),
            $transactionRepository,
            new ImportLogger($entityManager),
            $entityManager,
            $accountBalanceService,
            new \App\Cash\Infrastructure\Import\File\CashFileStorage($objectStorage, new TemporaryLocalFile($objectStorage), new LegacyXlsConverter(new TemporaryFileFactory(), \dirname(__DIR__, 6))),
            $this->createResolver($projectId, $centerId),
            new \App\Cash\Domain\Policy\CardPurchasePayeePolicy(),
        );

        $job = new CashFileImportJob(
            Uuid::uuid4()->toString(),
            $company,
            $account,
            'file',
            'transactions.csv',
            'file-hash',
            [
                'date' => 'Дата',
                'amount' => 'Сумма',
                'description' => 'Описание',
            ],
            ['stored_ext' => 'csv'],
        );

        $service->import($job, static function (): void {});

        self::assertCount(1, $persistedTransactions);
        self::assertSame($projectId, $persistedTransactions[0]->getProjectDirection()?->getId());
        self::assertSame($centerId, $persistedTransactions[0]->getResponsibilityCenterId());
    }

    public function testRejectsJobWithAccountFromAnotherCompanyBeforeStorageRead(): void
    {
        $company = new Company(Uuid::uuid4()->toString(), new User(Uuid::uuid4()->toString()));
        $foreignCompany = new Company(Uuid::uuid4()->toString(), new User(Uuid::uuid4()->toString()));
        $foreignAccount = new MoneyAccount(
            Uuid::uuid4()->toString(),
            $foreignCompany,
            MoneyAccountType::BANK,
            'Foreign account',
            'RUB',
        );
        $job = new CashFileImportJob(
            Uuid::uuid4()->toString(),
            $company,
            $foreignAccount,
            'file',
            'transactions.csv',
            'file-hash',
            [],
        );
        $objectStorage = $this->createMock(ObjectStorageInterface::class);
        $objectStorage->expects(self::never())->method('exists');

        $service = new CashFileImportService(
            new \App\Cash\Application\Service\Import\File\CashFileNormalizedRows(new \App\Cash\Infrastructure\Import\File\FileTabularReader(new LegacyXlsConverter(new TemporaryFileFactory(), \dirname(__DIR__, 6))), new CashFileRowNormalizer()),
            new \App\Cash\Application\Service\Import\File\CashFileDuplicatePlanner(new \App\Cash\Application\Service\Import\File\CashFileNormalizedRows(new \App\Cash\Infrastructure\Import\File\FileTabularReader(new LegacyXlsConverter(new TemporaryFileFactory(), \dirname(__DIR__, 6))), new CashFileRowNormalizer()), $this->createMock(CashTransactionRepository::class)),
            new CounterpartyNameNormalizer(),
            new CounterpartyFacade($this->createMock(CounterpartyRepository::class), $this->createMock(EntityManagerInterface::class)),
            $this->createMock(CashTransactionRepository::class),
            new ImportLogger($this->createMock(EntityManagerInterface::class)),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(AccountBalanceService::class),
            new \App\Cash\Infrastructure\Import\File\CashFileStorage($objectStorage, new TemporaryLocalFile($objectStorage), new LegacyXlsConverter(new TemporaryFileFactory(), \dirname(__DIR__, 6))),
            $this->createResolver(Uuid::uuid4()->toString(), Uuid::uuid4()->toString()),
            new \App\Cash\Domain\Policy\CardPurchasePayeePolicy(),
        );

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Счёт импорта принадлежит другой компании.');

        $service->import($job, static function (): void {});
    }

    private function createResolver(string $projectId, string $centerId): CashTransactionResponsibilityCenterResolver
    {
        $facade = $this->createMock(FinancialResponsibilityCenterFacade::class);
        $facade
            ->method('findGeneralPair')
            ->willReturn(new FinancialResponsibilityCenterProjectDTO($projectId, $centerId));

        return new CashTransactionResponsibilityCenterResolver($facade);
    }
}
