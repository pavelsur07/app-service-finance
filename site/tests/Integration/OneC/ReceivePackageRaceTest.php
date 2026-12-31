<?php

declare(strict_types=1);

namespace App\Tests\Integration\OneC;

use App\OneC\Application\ReceivePackageAction;
use App\OneC\Entity\OneCConnection;
use App\OneC\Exception\OneCApiException;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Process\Process;

/**
 * Повтор той же части из другой сессии: уже закоммиченный и одновременный.
 * Отвечаем как на повтор, без 500 и взаимной блокировки. Без DAMA-отката:
 * строки конкурента коммитит другая сессия, база чистится после теста.
 */
final class ReceivePackageRaceTest extends PostgresResetTestCase
{
    private Connection $writer;
    private string $connectionId;
    private string $token;
    private string $baseId;

    public function testImportDoesNotConflictWithConcurrentPackageReceipt(): void
    {
        $package = Uuid::uuid7()->toString();
        $body = json_decode($this->body($package), true, flags: \JSON_THROW_ON_ERROR);
        $body['kind'] = 'bank_statements';
        $body['balances'] = [];
        self::getContainer()->get(ReceivePackageAction::class)($this->token, static fn (): string => json_encode($body, \JSON_THROW_ON_ERROR));
        $company = $this->writer->fetchOne('SELECT company_id FROM onec_connection WHERE id = ?', [$this->connectionId]);
        $this->writer->beginTransaction();
        try {
            $this->writer->executeQuery('SELECT id FROM onec_connection WHERE id = ? FOR NO KEY UPDATE', [$this->connectionId]);
            $this->connection->executeStatement("SET lock_timeout = '500ms'");
            $handler = self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class);
            $handler(new \App\OneC\Message\ImportPackage($company, $this->connectionId, $package));
            self::assertNotNull($this->connection->fetchOne('SELECT import_result FROM onec_package WHERE package_id = ?', [$package]));
        } finally {
            $this->writer->rollBack();
            $this->connection->executeStatement('RESET lock_timeout');
        }
    }

    public function testTwoWorkersAndLostAcknowledgementPreserveTheFirstResult(): void
    {
        $db = $this->writer;
        $company = $db->fetchOne('SELECT company_id FROM onec_connection WHERE id = ?', [$this->connectionId]);
        $owner = $this->em->getReference(\App\Company\Entity\Company::class, $company);
        self::assertNotNull($owner);
        $project = new \App\Company\Entity\ProjectDirection(Uuid::uuid7()->toString(), $owner, 'Общий', \App\Company\Entity\ProjectDirection::CODE_GENERAL);
        $center = new \App\Company\Entity\FinancialResponsibilityCenter($company, \App\Company\Entity\FinancialResponsibilityCenter::CODE_GENERAL, \App\Company\Entity\FinancialResponsibilityCenter::NAME_GENERAL);
        $account = \App\Tests\Builders\Cash\MoneyAccountBuilder::aMoneyAccount()->forCompany($owner)->build();
        foreach ([$project, $center, new \App\Company\Entity\FinancialResponsibilityCenterProject($company, $project, $center), $account] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $dir = __DIR__.'/../../../src/OneC/Contract/';
        $hello = json_decode((string) file_get_contents($dir.'v1/examples/handshake_request.json'), true, flags: \JSON_THROW_ON_ERROR);
        $hello['base_id'] = $this->baseId;
        $hello['statement_schema_version'] = '2.0';
        $db->update('onec_connection', ['reconcile_enabled' => 1], ['id' => $this->connectionId]);
        self::getContainer()->get(\App\OneC\Application\HandshakeAction::class)($this->token, json_encode($hello, \JSON_THROW_ON_ERROR));
        $db->executeStatement('UPDATE onec_organization SET export_allowed = TRUE WHERE connection_id = ? AND present', [$this->connectionId]);
        $db->update('onec_bank_account', ['money_account_id' => $account->getId()], ['connection_id' => $this->connectionId]);

        $payload = json_decode((string) file_get_contents($dir.'v2/examples/bank_statements.json'), true, flags: \JSON_THROW_ON_ERROR);
        $payload['sync_mode'] = 'reconcile_v1';
        $payload['snapshot_complete'] = true;
        $payload['source']['base_id'] = $this->baseId;
        $package = $payload['package_id'] = Uuid::uuid7()->toString();
        $statement = &$payload['organizations'][0]['statements'][0];
        $line = $statement['operations'][0];
        $statement['balances']['incoming'] = '150000.00';
        $statement['balances']['closing'] = '250000.00';
        for ($i = 1; $i < 6; ++$i) {
            $line['document']['id'] = $line['id'] = Uuid::uuid4()->toString();
            $statement['operations'][] = $line;
        }
        unset($statement);
        $receive = self::getContainer()->get(ReceivePackageAction::class);
        $receive($this->token, static fn (): string => json_encode($payload, \JSON_THROW_ON_ERROR), 'bank_statements');
        $children = [];
        $db->beginTransaction();
        try {
            $db->executeQuery('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['onec_import', $this->connectionId]);
            for ($i = 0; $i < 2; ++$i) {
                $child = new Process([\PHP_BINARY, '-r', <<<'PHP'
                    require 'vendor/autoload.php';
                    (new Symfony\Component\Dotenv\Dotenv())->bootEnv('.env');
                    $kernel = new App\Kernel('test', true);
                    $kernel->boot();
                    $handler = $kernel->getContainer()->get('test.service_container')->get(App\OneC\MessageHandler\ImportPackageHandler::class);
                    echo "ready\n";
                    flush();
                    $handler(new App\OneC\Message\ImportPackage($argv[1], $argv[2], $argv[3]));
                    exit(73); // Процесс завершился после фиксации, до подтверждения сообщения.
                    PHP, $company, $this->connectionId, $package], dirname(__DIR__, 3), ['APP_ENV' => 'test'], timeout: 60);
                $children[] = $child;
                $child->start();
                self::assertTrue($child->waitUntil(static fn (string $type, string $out): bool => str_contains($out, "ready\n")));
            }
        } finally {
            $db->rollBack();
        }
        foreach ($children as $child) {
            self::assertSame(73, $child->wait(), $child->getErrorOutput());
        }
        $read = static fn () => $db->fetchOne('SELECT import_result FROM onec_package WHERE package_id = ?', [$package]);
        $first = $read();
        self::assertSame(6, json_decode($first, true, flags: \JSON_THROW_ON_ERROR)['created']);
        $handler = self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class);
        $handler(new \App\OneC\Message\ImportPackage($company, $this->connectionId, $package));
        self::assertSame($first, $read());
        $payload['snapshot_at'] = '2026-12-02T10:00:00+03:00';
        $payload['package_id'] = Uuid::uuid7()->toString();
        $receive($this->token, static fn (): string => json_encode($payload, \JSON_THROW_ON_ERROR), 'bank_statements');
        $handler(new \App\OneC\Message\ImportPackage($company, $this->connectionId, $payload['package_id']));
        self::assertSame('6', $db->fetchOne("SELECT import_result->>'duplicates' FROM onec_package WHERE package_id = ?", [$payload['package_id']]));
        self::assertSame(6, $db->fetchOne('SELECT count(*) FROM cash_transaction WHERE company_id = ?', [$company]));
        self::assertSame(6, $db->fetchOne('SELECT count(*) FROM onec_decision WHERE connection_id = ?', [$this->connectionId]));

        $invoices = json_decode((string) file_get_contents($dir.'v1/examples/package_part.json'), true, flags: \JSON_THROW_ON_ERROR);
        $invoices['base_id'] = $this->baseId;
        for ($i = 1; $i < 3; ++$i) {
            $invoices['documents'][] = array_replace($invoices['documents'][0], ['guid' => Uuid::uuid4()->toString()]);
        }
        foreach (['2026-12-01', '2026-12-02'] as $date) {
            $invoices['snapshot_at'] = $date.'T10:00:00Z';
            $invoices['package_id'] = Uuid::uuid7()->toString();
            $receive($this->token, static fn (): string => json_encode($invoices, \JSON_THROW_ON_ERROR));
            $handler(new \App\OneC\Message\ImportPackage($company, $this->connectionId, $invoices['package_id']));
            self::assertSame(3, $db->fetchOne('SELECT count(*) FROM customer_invoice WHERE connection_id = ? AND NOT cancelled', [$this->connectionId]));
        }
    }

    public function testBusyAccountIsRetryable(): void
    {
        $account = Uuid::uuid7()->toString();
        $company = Uuid::uuid7()->toString();
        $lock = new \App\Cash\Infrastructure\Lock\CashImportAccountLock($this->writer);
        self::assertTrue($lock->tryAcquire($company, $account));
        try {
            $this->expectException(\Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException::class);
            self::getContainer()->get(\App\Cash\Facade\CashFacade::class)->lockStatementImportUntilCommit($company, $account);
        } finally {
            $lock->release($company, $account);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = DriverManager::getConnection($this->connection->getParams());
        $em = new EntityManager($this->writer, $this->em->getConfiguration());
        $ownerId = Uuid::uuid7()->toString();
        $this->connectionId = Uuid::uuid7()->toString();
        $this->token = bin2hex(random_bytes(32));
        $this->baseId = Uuid::uuid4()->toString();
        $companyId = Uuid::uuid7()->toString();
        $owner = UserBuilder::aUser()->withId($ownerId)->withEmail($ownerId.'@example.test')->build();
        $connection = new OneCConnection($this->connectionId, $companyId, $ownerId, 'Race', hash('sha256', $this->token));
        $connection->handshake($this->baseId, ['config_name' => 'БухгалтерияПредприятия', 'config_version' => '3.0.1.1'], true, new \DateTimeImmutable());
        $em->persist($owner);
        $em->persist(CompanyBuilder::aCompany()->withId($companyId)->withOwner($owner)->build());
        $em->persist($connection);
        $em->flush();
        $this->writer->insert('onec_organization', ['connection_id' => $this->connectionId, 'guid' => '0b3c4d5e-6f70-4182-93a4-b5c6d7e8f901', 'name' => 'ООО Ромашка', 'present' => true, 'enabled' => false, 'export_allowed' => true], ['present' => 'boolean', 'enabled' => 'boolean', 'export_allowed' => 'boolean']);
    }

    protected function tearDown(): void
    {
        $this->writer->close();
        parent::tearDown();
    }

    public function testConcurrentCompetitorHoldingTheConnectionIsAwaitedAndGivesDuplicate(): void
    {
        $packageId = Uuid::uuid7()->toString();
        $body = $this->body($packageId);
        $params = $this->connection->getParams();
        // Конкурент повторяет шаги приёма: блокировка подключения, та же часть, last_success_at, коммит.
        // При FOR SHARE вместо FOR NO KEY UPDATE это взаимная блокировка (40P01).
        $child = new Process([\PHP_BINARY, '-r', <<<'PHP'
            $db = new PDO(getenv('DSN'), getenv('DBUSER'), getenv('DBPASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $db->beginTransaction();
            $db->prepare('SELECT 1 FROM onec_connection WHERE id = ? FOR SHARE')->execute([getenv('CONNECTION')]);
            $db->prepare("INSERT INTO onec_package (id, connection_id, package_id, part, parts_total, kind, period_from, period_to,
                include_open_outside_period, processor_version, versions, warnings, document_count, storage_path, sha256, byte_size, status, received_at)
                VALUES (gen_random_uuid(), ?, ?, 1, 1, 'invoices', '2026-11-01', '2026-11-30', false, '1.0', '{}', '[]', 0, 'onec/race', ?, 1, 'stored', now())")
                ->execute([getenv('CONNECTION'), getenv('PACKAGE'), getenv('SHA')]);
            echo "ready\n";
            usleep(1000000);
            $db->prepare('UPDATE onec_connection SET last_success_at = now() WHERE id = ?')->execute([getenv('CONNECTION')]);
            $db->commit();
            PHP], null, [
            'DSN' => \sprintf('pgsql:host=%s;port=%d;dbname=%s', $params['host'] ?? 'localhost', $params['port'] ?? 5432, $params['dbname'] ?? ''),
            'DBUSER' => $params['user'] ?? '', 'DBPASS' => $params['password'] ?? '',
            'CONNECTION' => $this->connectionId, 'PACKAGE' => $packageId, 'SHA' => hash('sha256', $body),
        ], timeout: 30);
        $child->start();
        self::assertTrue($child->waitUntil(static fn (string $type, string $out): bool => str_contains($out, "ready\n")), $child->getErrorOutput());

        $result = self::getContainer()->get(ReceivePackageAction::class)($this->token, static fn (): string => $body);

        self::assertSame(0, $child->wait(), $child->getErrorOutput());
        self::assertSame(['accepted' => true, 'package_id' => $packageId, 'part' => 1, 'status' => 'stored', 'duplicate' => true], $result);
        self::assertTrue($this->em->isOpen());
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM onec_package WHERE package_id = ?', [$packageId]));
    }

    public function testCommittedCompetitorWithSameBytesIsADuplicate(): void
    {
        $packageId = Uuid::uuid7()->toString();
        $body = $this->body($packageId);
        $this->competitor($packageId, hash('sha256', $body));

        $result = self::getContainer()->get(ReceivePackageAction::class)($this->token, static fn (): string => $body);

        self::assertSame(['accepted' => true, 'package_id' => $packageId, 'part' => 1, 'status' => 'stored', 'duplicate' => true], $result);
        self::assertTrue($this->em->isOpen());
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM onec_package WHERE package_id = ?', [$packageId]));
    }

    public function testCommittedCompetitorWithOtherBytesIsAConflict(): void
    {
        $packageId = Uuid::uuid7()->toString();
        $this->competitor($packageId, str_repeat('a', 64));

        try {
            self::getContainer()->get(ReceivePackageAction::class)($this->token, fn (): string => $this->body($packageId));
            self::fail('Ожидался конфликт пакета.');
        } catch (OneCApiException $e) {
            self::assertSame(409, $e->status);
            self::assertSame('package_conflict', $e->error);
        }
        self::assertTrue($this->em->isOpen());
    }

    private function competitor(string $packageId, string $sha256): void
    {
        $this->writer->insert('onec_package', [
            'id' => Uuid::uuid7()->toString(), 'connection_id' => $this->connectionId, 'package_id' => $packageId,
            'part' => 1, 'parts_total' => 1, 'kind' => 'invoices', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30',
            'include_open_outside_period' => 'false', 'processor_version' => '1.0', 'versions' => '{}', 'warnings' => '[]',
            'document_count' => 0, 'storage_path' => 'onec/race', 'sha256' => $sha256, 'byte_size' => 1, 'status' => 'stored',
            'received_at' => '2026-11-26 10:00:00',
        ]);
    }

    private function body(string $packageId): string
    {
        return json_encode([
            'package_id' => $packageId, 'base_id' => $this->baseId, 'kind' => 'invoices', 'processor_version' => '1.0',
            'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'include_open_outside_period' => false, 'snapshot_at' => '2026-11-20T09:00:00+03:00',
            'part' => 1, 'parts_total' => 1, 'warnings' => [], 'documents' => [], 'organization_guids' => ['0b3c4d5e-6f70-4182-93a4-b5c6d7e8f901'],
        ], \JSON_THROW_ON_ERROR);
    }
}
