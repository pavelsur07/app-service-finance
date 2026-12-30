<?php

declare(strict_types=1);

namespace App\Tests\Integration\Finance;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Finance\Application\CreateManualDocumentAction;
use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\Application\UpdateManualDocumentAction;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLFlow;
use App\Finance\Exception\DocumentConflictException;
use App\Finance\Repository\DocumentRepository;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\PersistentCollection;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

/**
 * Ручной документ ОПиУ из формы: документ, распределённая сумма транзакции ДДС и регистр — один
 * commit; правка проверяет остаток транзакции под блокировкой по свежей коллекции документов.
 */
final class ManualDocumentActionsTest extends IntegrationTestCase
{
    private Company $company;
    private ProjectDirection $project;
    private PLCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $user = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail(Uuid::uuid4()->toString().'@test.com')
            ->withPasswordHash('hash')
            ->build();
        $this->company = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($user)
            ->build();
        $this->project = new ProjectDirection(Uuid::uuid4()->toString(), $this->company, 'Основной');
        $this->category = (new PLCategory(Uuid::uuid4()->toString(), $this->company))
            ->setName('Расходы')
            ->setFlow(PLFlow::EXPENSE);

        foreach ([$user, $this->company, $this->project, $this->category] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
    }

    public function testCreateCommitsDocumentWithRegister(): void
    {
        $document = $this->makeDocument('2026-03-05', '250.00');

        self::getContainer()->get(CreateManualDocumentAction::class)($document);

        self::assertSame(1, $this->countDocuments());
        self::assertSame(['2026-03-05' => '250.00'], $this->registerExpenseByDay());
    }

    public function testCreateRollsBackDocumentWhenRegisterFails(): void
    {
        $this->failRegisterInserts();
        $document = $this->makeDocument('2026-03-05', '250.00');

        try {
            self::getContainer()->get(CreateManualDocumentAction::class)($document);
            self::fail('Сбой регистра не дошёл до вызывающего.');
        } catch (\Throwable $exception) {
            self::assertStringContainsString('pl register is down', $exception->getMessage());
        }

        self::assertSame(0, $this->countDocuments());
    }

    public function testRepeatedSubmissionReturnsFirstDocument(): void
    {
        $first = $this->makeDocument('2026-03-05', '250.00');
        self::getContainer()->get(CreateManualDocumentAction::class)($first);

        // Повтор той же формы: тот же ключ (= ID), новый объект из повторной отправки.
        $this->nextRequest();
        $result = self::getContainer()->get(CreateManualDocumentAction::class)(
            $this->makeDocument('2026-03-05', '250.00', (string) $first->getId()),
        );

        self::assertSame($first->getId(), $result->getId());
        self::assertSame(1, $this->countDocuments());
        self::assertSame(['2026-03-05' => '250.00'], $this->registerExpenseByDay());
    }

    public function testConcurrentSubmissionReturnsDocumentOfFirst(): void
    {
        $first = $this->makeDocument('2026-03-05', '250.00');
        self::getContainer()->get(CreateManualDocumentAction::class)($first);

        // Вторая отправка проверила ключ до commit первой: не нашла документ и упёрлась в PK.
        $this->nextRequest();
        $result = $this->actionMissingRepeat()($this->makeDocument('2026-03-05', '250.00', (string) $first->getId()));

        self::assertSame($first->getId(), $result->getId());
        self::assertSame(1, $this->countDocuments());
        self::assertSame(['2026-03-05' => '250.00'], $this->registerExpenseByDay());
    }

    public function testKeyOfForeignCompanyDocumentIsRejected(): void
    {
        $user = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail(Uuid::uuid4()->toString().'@test.com')
            ->withPasswordHash('hash')
            ->build();
        $foreignCompany = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($user)->build();
        $this->em->persist($user);
        $this->em->persist($foreignCompany);
        $this->em->flush();
        $foreign = new Document(Uuid::uuid7()->toString(), $foreignCompany);
        $foreign->setStatus(DocumentStatus::ACTIVE);
        $foreign->setDate(new \DateTimeImmutable('2026-03-05'));
        $foreign->setType(DocumentType::OTHER);
        $this->em->persist($foreign);
        $this->em->flush();
        $this->nextRequest();

        $this->expectException(UniqueConstraintViolationException::class);

        $this->actionMissingRepeat()($this->makeDocument('2026-03-05', '250.00', (string) $foreign->getId()));
    }

    public function testUpdateMovesRegisterToNewDay(): void
    {
        $document = $this->makeDocument('2026-03-05', '250.00');
        self::getContainer()->get(CreateManualDocumentAction::class)($document);

        $initialStatus = $document->getStatus();
        $initialDate = $document->getDate();
        $document->setDate(new \DateTimeImmutable('2026-03-07'));

        self::getContainer()->get(UpdateManualDocumentAction::class)($document, $initialStatus, $initialDate);

        self::assertSame(['2026-03-07' => '250.00'], $this->registerExpenseByDay());
    }

    public function testUpdateRejectsDocumentMovedConcurrently(): void
    {
        $document = $this->makeDocument('2026-03-05', '250.00');
        self::getContainer()->get(CreateManualDocumentAction::class)($document);

        // Форма загрузила документ за 05.03; параллельный запрос закоммитил перенос на 07.03.
        $this->connection->executeStatement(
            "UPDATE documents SET date = '2026-03-07 00:00:00' WHERE id = :id",
            ['id' => $document->getId()],
        );
        $document->setDate(new \DateTimeImmutable('2026-03-09'));

        try {
            self::getContainer()->get(UpdateManualDocumentAction::class)(
                $document,
                DocumentStatus::ACTIVE,
                new \DateTimeImmutable('2026-03-05'),
            );
            self::fail('Правка поверх параллельного переноса применена.');
        } catch (\DomainException $exception) {
            self::assertSame('Документ изменён другим пользователем — откройте его заново.', $exception->getMessage());
        }

        self::assertSame('2026-03-07 00:00:00', $this->connection->fetchOne(
            'SELECT date FROM documents WHERE id = :id',
            ['id' => $document->getId()],
        ));
    }

    public function testUpdateRejectsTypeChangedConcurrently(): void
    {
        $document = $this->makeDocument('2026-03-05', '250.00');
        self::getContainer()->get(CreateManualDocumentAction::class)($document);

        // Тип выбирает формулу агрегации регистра: параллельно сменён на marketplace_pl.
        $this->connection->executeStatement(
            'UPDATE documents SET type = :type WHERE id = :id',
            ['type' => DocumentType::MARKETPLACE_PL->value, 'id' => $document->getId()],
        );
        $document->setDescription('правка формы');

        $this->expectExceptionObject(new \DomainException('Документ изменён другим пользователем — откройте его заново.'));

        self::getContainer()->get(UpdateManualDocumentAction::class)(
            $document,
            DocumentStatus::ACTIVE,
            new \DateTimeImmutable('2026-03-05'),
        );
    }

    /** Поля вне регистра: версия формы проверена до блокировки, параллельная правка — после. */
    #[DataProvider('textChangedConcurrently')]
    public function testUpdateRejectsTextChangedConcurrently(string $sql): void
    {
        $document = $this->makeDocument('2026-03-05', '250.00');
        self::getContainer()->get(CreateManualDocumentAction::class)($document);
        $this->connection->executeStatement($sql, ['id' => $document->getId()]);
        $document->setDate(new \DateTimeImmutable('2026-03-09'));

        $this->expectException(DocumentConflictException::class);

        self::getContainer()->get(UpdateManualDocumentAction::class)($document, DocumentStatus::ACTIVE, new \DateTimeImmutable('2026-03-05'));
    }

    /** @return iterable<string, array{string}> */
    public static function textChangedConcurrently(): iterable
    {
        yield 'описание' => ["UPDATE documents SET description = 'чужая' WHERE id = :id"];
        yield 'номер' => ["UPDATE documents SET number = 'чужой' WHERE id = :id"];
        yield 'описание операции' => ["UPDATE document_operations SET comment = 'чужое' WHERE document_id = :id"];
    }

    public function testUpdateAcceptsSameOperationsInAnotherOrder(): void
    {
        $document = $this->makeDocument('2026-03-05', '100.00');
        $second = new DocumentOperation();
        $second->setPlCategory($this->category);
        $second->setProjectDirection($this->project);
        $second->setAmount('50.00');
        $document->addOperation($second);
        self::getContainer()->get(CreateManualDocumentAction::class)($document);

        // Порядок строк операций в БД не задан: коллекция формы — в обратном порядке.
        $operations = $document->getOperations();
        self::assertInstanceOf(PersistentCollection::class, $operations);
        $reversed = array_reverse($operations->getSnapshot());
        $operations->clear();
        foreach ($reversed as $operation) {
            $operations->add($operation);
        }
        $operations->takeSnapshot();

        self::getContainer()->get(UpdateManualDocumentAction::class)(
            $document,
            DocumentStatus::ACTIVE,
            new \DateTimeImmutable('2026-03-05'),
        );

        self::assertSame(['2026-03-05' => '150.00'], $this->registerExpenseByDay());
    }

    public function testUpdateRejectsOperationsChangedConcurrently(): void
    {
        $document = $this->makeDocument('2026-03-05', '400.25');
        self::getContainer()->get(CreateManualDocumentAction::class)($document);

        // Форма загрузила операцию на 400.25; параллельный запрос закоммитил 600.25.
        $this->connection->executeStatement(
            "UPDATE document_operations SET amount = '600.25' WHERE document_id = :id",
            ['id' => $document->getId()],
        );
        $document->setDate(new \DateTimeImmutable('2026-03-06'));

        try {
            self::getContainer()->get(UpdateManualDocumentAction::class)(
                $document,
                DocumentStatus::ACTIVE,
                new \DateTimeImmutable('2026-03-05'),
            );
            self::fail('Правка поверх параллельно изменённых операций применена.');
        } catch (\DomainException $exception) {
            self::assertSame('Документ изменён другим пользователем — откройте его заново.', $exception->getMessage());
        }

        self::assertSame('2026-03-05 00:00:00', $this->connection->fetchOne(
            'SELECT date FROM documents WHERE id = :id',
            ['id' => $document->getId()],
        ));
    }

    public function testUpdateSeesDocumentCreatedByConcurrentRequest(): void
    {
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($this->company)
            ->build();
        $transaction = CashTransactionBuilder::aCashTransaction()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($this->company)
            ->withMoneyAccount($account)
            ->withAmount('1000.00')
            ->withDirection(CashDirection::OUTFLOW)
            ->build();
        $this->em->persist($account);
        $this->em->persist($transaction);

        $document = $this->makeDocument('2026-03-05', '400.00');
        $transaction->addDocument($document);
        self::getContainer()->get(CreateManualDocumentAction::class)($document);

        // Коллекция документов транзакции загружена — как в форме правки до отправки.
        self::assertCount(1, $transaction->getDocuments());
        $this->insertConcurrentDocument($transaction, '500.00');

        $operation = $document->getOperations()->first();
        self::assertInstanceOf(DocumentOperation::class, $operation);
        $operation->setAmount('600.00');

        try {
            self::getContainer()->get(UpdateManualDocumentAction::class)(
                $document,
                DocumentStatus::ACTIVE,
                $document->getDate(),
            );
            self::fail('Документ превысил остаток транзакции ДДС, распределённый параллельным запросом.');
        } catch (\DomainException) {
        }

        self::assertSame('400.00', $this->connection->fetchOne(
            'SELECT SUM(amount) FROM document_operations WHERE document_id = :id',
            ['id' => $document->getId()],
        ));
        self::assertSame(['2026-03-05' => '400.00'], $this->registerExpenseByDay());
    }

    public function testUpdateSeesSiblingDocumentEditedByConcurrentRequest(): void
    {
        $transaction = $this->makeTransaction('1000.00');
        $document = $this->makeDocument('2026-03-05', '400.00');
        $sibling = $this->makeDocument('2026-03-05', '400.00');
        $transaction->addDocument($document);
        self::getContainer()->get(CreateManualDocumentAction::class)($document);
        $transaction->addDocument($sibling);
        self::getContainer()->get(CreateManualDocumentAction::class)($sibling);

        // Сосед и его операции загружены — как в форме правки до отправки; параллельная правка
        // соседа поднимает его до 600.
        self::assertCount(2, $transaction->getDocuments());
        self::assertSame('400.00', $sibling->getOperations()->first() instanceof DocumentOperation ? $sibling->getOperations()->first()->getAmount() : null);
        $this->connection->executeStatement(
            "UPDATE document_operations SET amount = '600.00' WHERE document_id = :id",
            ['id' => $sibling->getId()],
        );

        $operation = $document->getOperations()->first();
        self::assertInstanceOf(DocumentOperation::class, $operation);
        $operation->setAmount('600.00');

        try {
            self::getContainer()->get(UpdateManualDocumentAction::class)(
                $document,
                DocumentStatus::ACTIVE,
                $document->getDate(),
            );
            self::fail('Документ превысил остаток транзакции ДДС с соседом, изменённым параллельным запросом.');
        } catch (\DomainException) {
        }

        self::assertSame('400.00', $this->connection->fetchOne(
            'SELECT SUM(amount) FROM document_operations WHERE document_id = :id',
            ['id' => $document->getId()],
        ));
    }

    private function makeTransaction(string $amount): CashTransaction
    {
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($this->company)
            ->build();
        $transaction = CashTransactionBuilder::aCashTransaction()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($this->company)
            ->withMoneyAccount($account)
            ->withAmount($amount)
            ->withDirection(CashDirection::OUTFLOW)
            ->build();
        $this->em->persist($account);
        $this->em->persist($transaction);

        return $transaction;
    }

    /**
     * Следующий HTTP-запрос — свой EntityManager: созданное раньше в нём не висит.
     */
    private function nextRequest(): void
    {
        $this->em->clear();
        $company = $this->em->find(Company::class, $this->company->getId());
        $project = $this->em->find(ProjectDirection::class, $this->project->getId());
        $category = $this->em->find(PLCategory::class, $this->category->getId());
        \assert($company instanceof Company && $project instanceof ProjectDirection && $category instanceof PLCategory);
        [$this->company, $this->project, $this->category] = [$company, $project, $category];
    }

    /**
     * Action, чья проверка повтора не видит документ: как вторая из двух одновременных отправок.
     */
    private function actionMissingRepeat(): CreateManualDocumentAction
    {
        $repository = new class(self::getContainer()->get(ManagerRegistry::class)) extends DocumentRepository {
            public function findByIdAndCompany(string $id, string $companyId): ?Document
            {
                return null;
            }
        };

        return new CreateManualDocumentAction(
            $this->em,
            self::getContainer()->get(PLRegisterUpdater::class),
            $repository,
            self::getContainer()->get(ManagerRegistry::class),
        );
    }

    private function makeDocument(string $day, string $amount, ?string $id = null): Document
    {
        $document = new Document($id ?? Uuid::uuid7()->toString(), $this->company);
        $document->setStatus(DocumentStatus::ACTIVE);
        $document->setDate(new \DateTimeImmutable($day));
        $document->setType(DocumentType::OTHER);
        $document->setProjectDirection($this->project);

        $operation = new DocumentOperation();
        $operation->setPlCategory($this->category);
        $operation->setProjectDirection($this->project);
        $operation->setAmount($amount);
        $document->addOperation($operation);

        return $document;
    }

    private function insertConcurrentDocument(CashTransaction $transaction, string $amount): void
    {
        $documentId = Uuid::uuid4()->toString();
        $this->connection->insert('documents', [
            'id' => $documentId,
            'company_id' => $this->company->getId(),
            'date' => '2026-03-06 00:00:00',
            'type' => 'CASHFLOW_EXPENSE',
            'status' => 'ACTIVE',
            'cash_transaction_id' => $transaction->getId(),
        ]);
        $this->connection->insert('document_operations', [
            'id' => Uuid::uuid4()->toString(),
            'document_id' => $documentId,
            'amount' => $amount,
            'category_id' => $this->category->getId(),
        ]);
    }

    /**
     * Триггер живёт в транзакции теста и откатывается вместе с ней.
     */
    private function failRegisterInserts(): void
    {
        $this->connection->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.fail_pl_register() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'pl register is down';
            END
            $$
            SQL);
        $this->connection->executeStatement(
            'CREATE TRIGGER fail_pl_register BEFORE INSERT ON pl_daily_totals FOR EACH ROW EXECUTE FUNCTION pg_temp.fail_pl_register()',
        );
    }

    private function countDocuments(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM documents WHERE company_id = :company',
            ['company' => $this->company->getId()],
        );
    }

    /**
     * @return array<string, string>
     */
    private function registerExpenseByDay(): array
    {
        /** @var array<string, string> $rows */
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT TO_CHAR(date, \'YYYY-MM-DD\'), SUM(amount_expense)::text FROM pl_daily_totals WHERE company_id = :company GROUP BY date HAVING SUM(amount_expense) <> 0 ORDER BY date',
            ['company' => $this->company->getId()],
        );

        return $rows;
    }
}
