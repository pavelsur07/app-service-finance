<?php

declare(strict_types=1);

namespace App\Tests\Functional\OneC;

use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\OneC\Application\CreateConnectionAction;
use App\Shared\Service\Storage\ObjectStorageInterface;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class PackagesTest extends WebTestCaseBase
{
    private const URL = '/api/onec/v1/packages';
    private const ORG = '23c15967-e31e-49bb-afa7-8441c7784b63';
    private const ORG2 = '5b1d7a2e-9c4f-4e21-8a3b-6d0f2c9e7b14';
    private const UNSET = "\0unset";

    public function testPreviewInBatches(): void
    {
        [$client, $token] = $this->connection();
        $dir = __DIR__.'/../../../src/OneC/Contract/v1/examples/';
        $client->request('POST', '/api/onec/v1/handshake', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: (string) file_get_contents($dir.'handshake_request.json'));
        $id = $this->decode($client)['connection_id'];
        $db = $this->em()->getConnection();
        $company = $db->fetchOne('SELECT company_id FROM onec_connection WHERE id = ?', [$id]);
        $accounts = $db->fetchAllAssociativeIndexed('SELECT guid, organization_guid, currency, money_account_id FROM onec_bank_account WHERE connection_id = ?', [$id]);
        $header = json_decode((string) file_get_contents($dir.'bank_statements.json'), true, flags: \JSON_THROW_ON_ERROR);
        $header['organization_guids'] = json_encode($header['organization_guids'], \JSON_THROW_ON_ERROR);
        $header['snapshot_complete'] = false;
        $line = (object) $header['documents'][0];
        $max = '1' === getenv('ONEC_LOAD_TEST') ? 10000 : 2;
        $parts = static function () use ($line, $max): \Generator {
            for ($part = 0; $part < $max; ++$part) {
                $batch = [];
                for ($i = 0; $i < 500; ++$i) {
                    $doc = clone $line;
                    $doc->guid = sprintf('00000000-0000-4000-8000-%012d', 500 * $part + $i);
                    $batch[] = $doc;
                }
                yield $batch;
            }
        };
        $message = new \App\OneC\Message\ImportPackage($company, $id, $header['package_id']);
        $action = self::getContainer()->get(\App\OneC\Application\ReconcileStatementsAction::class);
        $report = $this->em()->wrapInTransaction(static fn () => $action($message, $header, $accounts, $parts(), null));
        self::assertSame($max * 500, $report['unlinked']);
        self::assertCount(100, $report['issues']);
        self::assertSame(0, $db->fetchOne('SELECT count(*) FROM onec_movement WHERE connection_id = ?', [$id]));
    }

    public function testReconcileLifecycle(): void
    {
        [$client, $token] = $this->connection();
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $dir = __DIR__.'/../../../src/OneC/Contract/';
        $hello = json_decode((string) file_get_contents($dir.'v1/examples/handshake_request.json'), true, flags: \JSON_THROW_ON_ERROR);
        $secondBank = Uuid::uuid4()->toString();
        $hello['organizations'][0]['bank_accounts'][] = array_replace($hello['organizations'][0]['bank_accounts'][0], [
            'guid' => $secondBank, 'number' => '40702810900000000002',
        ]);
        $hello['statement_schema_version'] = '2.0';
        $db = $this->em()->getConnection();
        $db->update('onec_connection', ['reconcile_enabled' => 1], ['token_hash' => hash('sha256', $token)]);
        $client->jsonRequest('POST', '/api/onec/v1/handshake', $hello, $headers);
        $response = $this->decode($client);
        self::assertSame(['append_only', 'reconcile_v1'], $response['settings']['statement_sync_modes']);
        $id = $response['connection_id'];
        $db = $this->em()->getConnection();
        $db->executeStatement('UPDATE onec_organization SET export_allowed = TRUE WHERE connection_id = ?', [$id]);
        $company = $db->fetchOne('SELECT company_id FROM onec_connection WHERE id = ?', [$id]);
        $owner = $this->em()->getReference(Company::class, $company);
        self::assertNotNull($owner);
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $owner, 'Общий', ProjectDirection::CODE_GENERAL);
        $center = new FinancialResponsibilityCenter($company, FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);
        $this->em()->persist($project);
        $this->em()->persist($center);
        $this->em()->persist(new FinancialResponsibilityCenterProject($company, $project, $center));
        $account = \App\Tests\Builders\Cash\MoneyAccountBuilder::aMoneyAccount()->forCompany($owner)->build();
        $other = \App\Tests\Builders\Cash\MoneyAccountBuilder::aMoneyAccount()->forCompany($owner)->withId(Uuid::uuid7()->toString())->withIndex(2)->build();
        $category = \App\Tests\Builders\Cash\CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid7()->toString())->withCompany($owner)->build();
        $this->em()->persist($category);
        $this->em()->persist($other);
        $this->em()->persist($account);
        $this->em()->flush();
        $db->executeStatement('UPDATE onec_bank_account SET money_account_id = ? WHERE connection_id = ? AND guid <> ?', [$account->getId(), $id, $secondBank]);
        $db->executeStatement('UPDATE onec_bank_account SET money_account_id = ? WHERE connection_id = ? AND guid = ?', [$other->getId(), $id, $secondBank]);
        $package = json_decode((string) file_get_contents($dir.'v2/examples/bank_statements.json'), true, flags: \JSON_THROW_ON_ERROR);
        $package += ['sync_mode' => 'reconcile_v1', 'snapshot_complete' => true];
        $package['period'] = ['from' => '2026-09-01', 'to' => '2026-10-31'];
        $empty = $package['organizations'][0]['statements'][0];
        $empty['operations'] = [];
        $empty['balances'] = array_fill_keys(array_keys($empty['balances']), '0.00');
        $empty['account']['id'] = $secondBank;
        $empty['account']['number'] = '40702810900000000002';
        $package['organizations'][0]['statements'][] = $empty;
        $apply = function (int $day, array $rows, bool $append = false, int $hour = 10, int $bank = 0) use ($client, $headers, $package, $db, $id, $company): array {
            $pid = Uuid::uuid7()->toString();
            if ($append) {
                unset($package['sync_mode'], $package['snapshot_complete']);
            }
            $package['snapshot_at'] = sprintf('2026-12-%02dT%02d:00:00Z', $day, $hour);
            $package['package_id'] = $pid;
            $package['organizations'][0]['statements'][0]['operations'] = [];
            $package['organizations'][0]['statements'][$bank]['operations'] = $rows;
            $client->jsonRequest('POST', '/api/onec/v1/bank-statements', $package, $headers);
            self::assertResponseIsSuccessful();
            $handler = self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class);
            $message = new \App\OneC\Message\ImportPackage($company, $id, $pid);
            if (1 === $day) {
                self::assertSame(1, $handler->preview($message)['created']);
                self::assertSame(0, $db->fetchOne('SELECT count(*) FROM cash_transaction WHERE company_id = ?', [$company]));
                self::assertSame(0, $db->fetchOne('SELECT count(*) FROM onec_movement WHERE connection_id = ?', [$id]));
            }
            if (19 === $day) {
                $db->update('onec_connection', ['reconcile_enabled' => 0], ['id' => $id]);
            }
            $handler($message);
            $handler($message);

            return json_decode($db->fetchOne('SELECT import_result FROM onec_package WHERE connection_id = ? AND package_id = ?', [$id, $pid]), true, flags: \JSON_THROW_ON_ERROR);
        };
        $line = $package['organizations'][0]['statements'][0]['operations'][0];
        $line['amount'] = '100000.00';
        $line['operation_date'] = '2026-09-15';
        $read = static fn () => $db->fetchAllAssociative('SELECT id, amount, occurred_at, deleted_at, project_direction_id FROM cash_transaction WHERE company_id = ?', [$company]);
        self::assertSame(1, $apply(1, [$line])['created']);
        self::assertNotNull($db->fetchOne('SELECT last_applied_at FROM onec_connection WHERE id = ?', [$id]));
        $otherSession = \Doctrine\DBAL\DriverManager::getConnection($db->getParams());
        try {
            self::assertFalse($otherSession->fetchOne('SELECT pg_try_advisory_xact_lock(hashtext(?), hashtext(?))', ['onec_import', $id]));
            self::assertTrue($otherSession->fetchOne('SELECT pg_try_advisory_xact_lock(hashtext(?), hashtext(?))', ['onec_import', Uuid::uuid7()->toString()]));
        } finally {
            $otherSession->close();
        }
        $original = $read()[0];
        $db->update('cash_transaction', ['cashflow_category_id' => $category->getId(), 'project_direction_id' => $project->getId()], ['id' => $original['id']]);
        $db->insert('cash_transaction_split', [
            'id' => Uuid::uuid7()->toString(), 'cash_transaction_id' => $original['id'], 'company_id' => $company,
            'cashflow_category_id' => $category->getId(), 'amount' => $original['amount'], 'source' => 'manual',
        ]);
        $original = $read()[0];
        self::assertSame($project->getId(), $original['project_direction_id']);
        self::assertSame(1, $apply(2, [$line])['duplicates']);
        self::assertSame(1, $apply(3, [])['missing']);
        self::assertSame([$original], $read());
        $line['amount'] = '95000.00';
        $line['operation_date'] = '2026-10-18';
        self::assertSame(1, $apply(4, [$line])['updated']);
        self::assertSame([array_replace($original, ['amount' => '95000.00', 'occurred_at' => '2026-10-18'])], $read());
        $split = static fn () => $db->fetchAssociative('SELECT cashflow_category_id, amount, source FROM cash_transaction_split WHERE company_id = ? AND cash_transaction_id = ?', [$company, $original['id']]);
        self::assertSame(['cashflow_category_id' => $category->getId(), 'amount' => '95000.00', 'source' => 'manual'], $split());
        $cash = self::getContainer()->get(\App\Cash\Facade\CashFacade::class);
        $turnover = static fn (string $month): string => $cash->sumTurnoversByAccount($company, [(string) $account->getId()], new \DateTimeImmutable($month.'-01'), new \DateTimeImmutable($month.'-30'))[$account->getId()]['inflow'] ?? '0.00';
        self::assertSame('0.00', $turnover('2026-09'));
        self::assertSame('95000.00', $turnover('2026-10'));
        $balances = static fn () => self::getContainer()->get(\App\Cash\Facade\CashFacade::class)->getClosingBalancesUpToDate($company, new \DateTimeImmutable('2026-10-31'), [(string) $account->getId(), (string) $other->getId()]);
        self::assertSame(1, $apply(4, [$line], hour: 11, bank: 1)['updated']);
        self::assertSame('0.00', $turnover('2026-10'));
        self::assertSame('95000.00', $balances()[$other->getId()]);
        self::assertSame('0.00', $balances()[$account->getId()] ?? '0.00');
        self::assertSame(1, $apply(4, [$line], hour: 12)['updated']);
        self::assertSame('95000.00', $balances()[$account->getId()]);
        self::assertSame('0.00', $balances()[$other->getId()]);
        $db->update('cash_transaction', ['description' => 'Вручную', 'imported_description_overridden' => 1], ['id' => $original['id']]);
        $line['purpose'] = 'Обновлённое назначение';
        $line['counterparty']['inn'] = '7707083893';
        self::assertSame(1, $apply(4, [$line], hour: 13)['updated']);
        self::assertSame('Вручную', $db->fetchOne('SELECT description FROM cash_transaction WHERE id = ?', [$original['id']]));
        self::assertSame('7707083893', $db->fetchOne('SELECT c.inn FROM cash_transaction t JOIN counterparty c ON c.id = t.counterparty_id AND c.company_id = t.company_id WHERE t.id = ?', [$original['id']]));
        self::assertSame('Обновлённое назначение', $db->fetchOne("SELECT received->>'description' FROM onec_movement WHERE connection_id = ?", [$id]));
        foreach (['deletion_mark' => true, 'confirmation' => 'unconfirmed'] as $field => $value) {
            $inactive = $line;
            $inactive['status'][$field] = $value;
            $hour = 'deletion_mark' === $field ? 14 : 17;
            self::assertSame(1, $apply(4, [$inactive], hour: $hour)['deactivated']);
            self::assertSame(1, $apply(4, [$inactive], hour: $hour + 1)['duplicates']);
            self::assertSame('0.00', $turnover('2026-10'));
            self::assertSame(1, $apply(4, [$line], hour: $hour + 2)['restored']);
            self::assertSame('95000.00', $turnover('2026-10'));
        }
        $line['status']['posted'] = false;
        $line['amount'] = '93000.00';
        self::assertSame(1, $apply(5, [$line])['deactivated']);
        self::assertNotNull($read()[0]['deleted_at']);
        $line['status']['posted'] = true;
        self::assertSame(1, $apply(4, [$line])['stale']);
        self::assertSame('snapshot_collision', $apply(5, [$line])['issues'][0]['code']);
        $line['amount'] = '92000.00';
        self::assertSame(1, $apply(6, [$line])['restored']);
        self::assertSame('92000.00', $read()[0]['amount']);
        self::assertSame(['cashflow_category_id' => $category->getId(), 'amount' => '92000.00', 'source' => 'manual'], $split());
        self::assertNull($read()[0]['deleted_at']);
        self::assertSame($original['id'], $read()[0]['id']);
        $line['status']['posted'] = null;
        self::assertSame('unknown_status', $apply(7, [$line])['issues'][0]['code']);
        self::assertNull($read()[0]['deleted_at']);
        $line['status']['posted'] = true;
        $db->update('cash_transaction', ['amount' => '90000.00'], ['id' => $original['id']]);
        $line['amount'] = '85000.00';
        self::assertSame('manual_override_conflict', $apply(8, [$line])['issues'][0]['code']);
        self::assertSame('90000.00', $read()[0]['amount']);
        $actor = Uuid::uuid7()->toString();
        $resolve = self::getContainer()->get(\App\OneC\Application\ResolveMovementAction::class);
        $resolve($company, $id, self::ORG, $line['id'], $db->fetchOne('SELECT package_id FROM onec_movement WHERE connection_id = ?', [$id]), 'keep', $actor);
        self::assertSame(1, $apply(9, [$line])['duplicates']);
        self::assertSame('90000.00', $read()[0]['amount']);
        $line['amount'] = '80000.00';
        $db->update('cash_transaction', ['counterparty_id' => null], ['id' => $original['id']]);
        self::assertSame(1, $apply(10, [$line])['conflicts']);
        $pid = $db->fetchOne('SELECT package_id FROM onec_movement WHERE connection_id = ?', [$id]);
        $resolve($company, $id, self::ORG, $line['id'], $pid, 'apply', $actor);
        self::assertSame('80000.00', $read()[0]['amount']);
        self::assertSame(2, $db->fetchOne('SELECT count(*) FROM onec_decision WHERE connection_id = ? AND actor = ?', [$id, $actor]));
        self::assertNull($db->fetchOne('SELECT counterparty_id FROM cash_transaction WHERE id = ?', [$original['id']]));
        $changedParty = $line;
        $changedParty['counterparty']['inn'] = '7701234567';
        self::assertSame('manual_override_conflict', $apply(10, [$changedParty], hour: 11)['issues'][0]['code']);
        self::assertNull($db->fetchOne('SELECT counterparty_id FROM cash_transaction WHERE id = ?', [$original['id']]));
        $line['purpose'] = 'Другое назначение';
        self::assertSame(1, $apply(11, [$line])['updated']);
        self::assertSame(1, $apply(12, [])['missing']);
        $pid = $db->fetchOne('SELECT package_id FROM onec_movement WHERE connection_id = ?', [$id]);
        $resolve($company, $id, self::ORG, $line['id'], $pid, 'keep', $actor);
        self::assertSame(0, $apply(13, [])['missing']);
        $apply(14, [$line]);
        self::assertSame(1, $apply(15, [])['missing']);
        $pid = $db->fetchOne('SELECT package_id FROM onec_movement WHERE connection_id = ?', [$id]);
        $ownerUser = $this->em()->find(\App\Company\Entity\User::class, $db->fetchOne('SELECT created_by_user_id FROM onec_connection WHERE id = ?', [$id]));
        self::assertNotNull($ownerUser);
        $client->loginUser($ownerUser);
        $this->setClientSessionValue($client, 'active_company_id', $company);
        $path = '/api/onec/connections/'.$id.'/movements/'.self::ORG.'/'.$line['id'].'/'.$pid.'/cancel';
        $client->request('POST', $path);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/api/onec/connections/'.$id.'?discrepancies_page=2');
        $secondPage = $this->decode($client);
        self::assertSame([], $secondPage['discrepancies']);
        $client->request('GET', '/api/onec/connections/'.$id);
        $version = $this->decode($client)['discrepancies'][0]['current_version'];
        $db->update('cash_transaction', ['amount' => '79000.00'], ['id' => $original['id']]);
        $client->jsonRequest('POST', $path, ['current_version' => $version], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame(409);
        self::assertNull($read()[0]['deleted_at']);
        $db->update('cash_transaction', ['amount' => '80000.00'], ['id' => $original['id']]);
        $client->jsonRequest('POST', $path, ['current_version' => $version], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame(204);
        self::assertNotNull($read()[0]['deleted_at']);
        $undoPath = substr($path, 0, -6).'undo';
        $client->request('POST', $undoPath, server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame(204);
        self::assertNull($read()[0]['deleted_at']);
        $client->request('POST', $undoPath, server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame(409);
        self::assertNull($apply(13, [])['applied_at']);
        $unknown = array_replace($line, ['id' => Uuid::uuid4()->toString()]);
        self::assertSame(1, $apply(13, [$unknown], true)['stale']);
        self::assertCount(1, $read());
        $db->update('cash_transaction', ['amount' => '77000.00'], ['id' => $original['id']]);
        $line['status']['posted'] = false;
        self::assertSame(1, $apply(16, [$line])['conflicts']);
        self::assertSame('unresolved_conflict', $apply(16, [], hour: 11)['issues'][0]['code']);
        $latest = $db->fetchOne('SELECT package_id FROM onec_movement WHERE connection_id = ?', [$id]);
        $decisionPath = str_replace($pid, $latest, substr($path, 0, -6));
        $client->request('POST', $decisionPath.'apply', server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame(409);
        $db->update('cash_transaction', ['amount' => '76000.00'], ['id' => $original['id']]);
        $client->request('POST', $decisionPath.'cancel', server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame(409);
        self::assertNull($read()[0]['deleted_at']);
        self::assertSame(1, $apply(16, [$line], hour: 12)['conflicts']);
        $latest = $db->fetchOne('SELECT package_id FROM onec_movement WHERE connection_id = ?', [$id]);
        $client->request('POST', str_replace($pid, $latest, $path), server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $apply(16, [$line], hour: 12)['duplicates']);
        self::assertSame(1, $apply(16, [$line], hour: 13)['duplicates']);
        $line['status']['posted'] = true;
        $line['amount'] = '76000.00';
        self::assertSame(1, $apply(16, [$line], hour: 14)['restored']);
        $line['status']['posted'] = false;
        self::assertSame(1, $apply(16, [$line], hour: 15)['deactivated']);
        $latest = $db->fetchOne('SELECT package_id FROM onec_movement WHERE connection_id = ?', [$id]);
        $client->request('POST', str_replace($pid, $latest, $undoPath), server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $apply(16, [$line], hour: 16)['duplicates']);
        self::assertSame('true', $db->fetchOne("SELECT applied->>'active' FROM onec_movement WHERE connection_id = ?", [$id]));
        self::assertNull($read()[0]['deleted_at']);
        $line['status']['posted'] = true;
        $db->executeStatement('DELETE FROM onec_movement WHERE connection_id = ?', [$id]);
        $db->update('cash_transaction', ['deleted_at' => '2026-12-17', 'delete_reason' => 'manual'], ['id' => $original['id']]);
        self::assertSame('manual_deletion', $apply(17, [$line])['issues'][0]['code']);
        $db->update('companies', ['finance_lock_before' => '2026-11-01'], ['id' => $company]);
        $latest = $db->fetchOne('SELECT package_id FROM onec_movement WHERE connection_id = ?', [$id]);
        $client->request('POST', str_replace($pid, $latest, substr($path, 0, -6)).'keep', server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'onec_api')]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $apply(18, [$line])['duplicates']);
        $db->update('onec_bank_account', ['money_account_id' => null], ['connection_id' => $id, 'guid' => $secondBank]);
        self::assertSame(1, $apply(18, [$unknown], hour: 11, bank: 1)['unlinked']);
        $db->update('onec_bank_account', ['money_account_id' => $other->getId()], ['connection_id' => $id, 'guid' => $secondBank]);
        $cleared = $apply(18, [], hour: 12);
        self::assertTrue($cleared['scopes'][self::ORG]['success']);
        self::assertNull($db->fetchOne('SELECT issue FROM onec_movement WHERE connection_id = ? AND guid = ?', [$id, $unknown['id']]));
        self::assertSame(1, $apply(18, [$unknown], hour: 11, bank: 1)['stale']);
        self::assertSame('unsupported_sync_mode', $apply(19, [$line])['code']);
        $this->expectException(\DomainException::class);
        $resolve($company, $id, self::ORG, $line['id'], $pid, 'apply', $actor);
    }

    public function testUnsupportedModeAndIncompleteInvoicesAreRejected(): void
    {
        [$client, $token, $base] = $this->connected();
        foreach (['reconcile_v1', 'future'] as $mode) {
            $this->send($client, $token, $this->body($base, [
                'kind' => 'bank_statements', 'sync_mode' => $mode, 'snapshot_complete' => true,
                'balances' => [], 'parts_total' => 1, 'documents' => [],
            ]));
            self::assertResponseStatusCodeSame(422);
            self::assertSame('unsupported_sync_mode', $this->error($client));
        }
        $this->send($client, $token, $this->body($base, ['snapshot_complete' => false, 'parts_total' => 1]));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->pipeline()->getSent());
    }

    public function testMissingCountsSeparatelyFromConflicts(): void
    {
        [$client, $token, $base] = $this->connected();
        $id = Uuid::uuid7()->toString();
        $this->send($client, $token, $this->body($base, ['package_id' => $id, 'parts_total' => 1]));
        $url = '/api/onec/v1/imports/'.$id;
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $db = $this->em()->getConnection();
        $result = ['missing' => 1, 'updated' => 2, 'deactivated' => 3, 'restored' => 4, 'stale' => 5];
        $db->update('onec_package', ['import_result' => json_encode($result, \JSON_THROW_ON_ERROR)], ['package_id' => $id]);
        $client->request('GET', $url, server: $auth);
        self::assertSame('completed_with_errors', $this->decode($client)['status']);
        self::assertEquals($result, $this->decode($client)['result']);
        $result += ['errors' => 2, 'conflicts' => 1, 'unlinked' => 3];
        $db->update('onec_package', ['import_result' => json_encode($result, \JSON_THROW_ON_ERROR)], ['package_id' => $id]);
        $client->request('GET', $url.'/errors', server: $auth);
        self::assertSame(6, $this->decode($client)['total']);
    }

    public function testUniversalStatementRequiresHandshakeFirst(): void
    {
        [$client, $token] = $this->connection();
        $body = (string) file_get_contents(__DIR__.'/../../../src/OneC/Contract/v2/examples/bank_statements.json');
        $client->request('POST', '/api/onec/v1/bank-statements', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: $body);
        self::assertResponseStatusCodeSame(409);
    }

    public function testUniversalStatementsAreNegotiatedAndProcessedWithoutGrantingInvoiceAccess(): void
    {
        [$client, $token] = $this->connection();
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $dir = __DIR__.'/../../../src/OneC/Contract/';
        $hello = json_decode((string) file_get_contents($dir.'v1/examples/handshake_request.json'), true, flags: \JSON_THROW_ON_ERROR);
        $hello['config_name'] = 'ДругойПрофиль';
        $hello['statement_schema_version'] = '2.0';
        $client->jsonRequest('POST', '/api/onec/v1/handshake', $hello, $headers);
        $response = $this->decode($client);
        self::assertSame('connected', $response['status']);
        self::assertSame('2.0', $response['settings']['statement_schema_version']);
        $id = $response['connection_id'];
        $db = $this->em()->getConnection();
        $db->executeStatement('UPDATE onec_organization SET export_allowed = TRUE WHERE connection_id = ?', [$id]);
        $company = $db->fetchOne('SELECT company_id FROM onec_connection WHERE id = ?', [$id]);
        $owner = $this->em()->getReference(Company::class, $company);
        self::assertNotNull($owner);
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $owner, 'Общий', ProjectDirection::CODE_GENERAL);
        $center = new FinancialResponsibilityCenter($company, FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);
        $this->em()->persist($project);
        $this->em()->persist($center);
        $this->em()->persist(new FinancialResponsibilityCenterProject($company, $project, $center));
        $account = \App\Tests\Builders\Cash\MoneyAccountBuilder::aMoneyAccount()->forCompany($owner)->build();
        $this->em()->persist($account);
        $this->em()->flush();
        $db->executeStatement('UPDATE onec_bank_account SET money_account_id = ? WHERE connection_id = ?', [$account->getId(), $id]);
        $client->request('POST', '/api/onec/v1/customer-invoices', server: $headers, content: (string) file_get_contents($dir.'v1/examples/package_part.json'));
        self::assertResponseStatusCodeSame(422);

        $url = '/api/onec/v1/bank-statements';
        $package = json_decode((string) file_get_contents($dir.'v2/examples/bank_statements.json'), true, flags: \JSON_THROW_ON_ERROR);
        $package['source']['configuration'] = 'custom';
        $package['parts_total'] = 2;
        $statement = &$package['organizations'][0]['statements'][0];
        $statement['balances']['closing'] = '0.00';
        $client->jsonRequest('POST', $url, $package, $headers);
        self::assertResponseStatusCodeSame(422);
        $statement['balances']['closing'] = '125000.00';
        $client->jsonRequest('POST', $url, $package, $headers);
        self::assertResponseIsSuccessful();
        $client->jsonRequest('POST', $url, $package, $headers);
        self::assertTrue($this->decode($client)['duplicate']);
        $package['part'] = 2;
        $statement['operations'][0]['id'] = Uuid::uuid7()->toString();
        $statement['operations'][0]['status']['confirmation'] = 'unconfirmed';
        $statement['operations'][1] = $statement['operations'][0];
        $statement['operations'][1]['id'] = Uuid::uuid7()->toString();
        $statement['operations'][1]['status']['confirmation'] = 'unknown';
        $statement['operations'][1]['status']['posted'] = null;
        $client->jsonRequest('POST', $url, $package, $headers);
        self::assertResponseIsSuccessful();
        self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class)(new \App\OneC\Message\ImportPackage($company, $id, $package['package_id']));
        $result = json_decode($db->fetchOne('SELECT import_result FROM onec_package WHERE connection_id = ? AND part = 1', [$id]), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $result['created']);
        self::assertSame(2, $result['skipped']);
        $balance = $result['reconciliation'][$statement['account']['id']];
        self::assertSame($balance['opening_delta'], $balance['closing_delta']);
        $movement = $db->fetchAssociative("SELECT external_id, amount FROM cash_transaction WHERE company_id = ? AND import_source = 'onec'", [$company]);
        self::assertNotFalse($movement);
        $guid = '5d1c2a10-2222-4000-8000-000000000011';
        self::assertSame($hello['base_id'].':'.$guid, $movement['external_id']);

        $package['package_id'] = Uuid::uuid7()->toString();
        $package['part'] = $package['parts_total'] = 1;
        $statement['operations'] = [$statement['operations'][0]];
        $statement['operations'][0]['id'] = $guid;
        $statement['operations'][0]['status']['confirmation'] = 'confirmed';
        $repeat = function () use ($client, $url, &$package, $headers, $company, $id, $db): array {
            $package['package_id'] = Uuid::uuid7()->toString();
            $client->jsonRequest('POST', $url, $package, $headers);
            self::assertResponseIsSuccessful();
            self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class)(new \App\OneC\Message\ImportPackage($company, $id, $package['package_id']));

            return json_decode($db->fetchOne('SELECT import_result FROM onec_package WHERE connection_id = ? AND package_id = ?', [$id, $package['package_id']]), true, flags: \JSON_THROW_ON_ERROR);
        };
        $same = $repeat();
        self::assertSame([0, 1, 0], [$same['created'], $same['duplicates'], $same['errors']]);
        $db->executeStatement("UPDATE cash_transaction SET external_id = ? WHERE company_id = ? AND import_source = 'onec'", [$guid, $company]);
        $statement['operations'][0]['purpose'] .= "\r\n";
        $legacy = $repeat();
        self::assertSame([0, 1, 0], [$legacy['created'], $legacy['duplicates'], $legacy['errors']]);

        $statement['operations'][0]['amount'] = '26000.00';
        $statement['balances']['incoming'] = '26000.00';
        $statement['balances']['closing'] = '126000.00';
        $repeat();
        $client->request('GET', '/api/onec/v1/imports/'.$package['package_id'].'/errors', server: $headers);
        self::assertSame('movement_changed', $this->decode($client)['items'][0]['code']);
        self::assertSame(['25000.00'], $db->fetchFirstColumn("SELECT amount FROM cash_transaction WHERE company_id = ? AND import_source = 'onec'", [$company]));

        $db->executeStatement("UPDATE cash_transaction SET deleted_at = CURRENT_TIMESTAMP WHERE company_id = ? AND import_source = 'onec'", [$company]);
        $statement['operations'][0]['status']['deletion_mark'] = true;
        $cancelled = $repeat();
        self::assertSame([0, 1, 0], [$cancelled['created'], $cancelled['skipped'], $cancelled['errors']]);
    }

    public function testAcceptedGuidAndLegacyCoverageCanBeInspected(): void
    {
        [$client, $token, $base] = $this->connected();
        $id = '11111111-1111-1111-1111-1111111111ab';
        $this->send($client, $token, $this->body($base, ['package_id' => $id, 'parts_total' => 1, 'coverage' => [], 'documents' => []]));
        self::assertResponseIsSuccessful();
        $message = $this->pipeline()->getSent()[0]->getMessage();
        self::assertInstanceOf(\App\OneC\Message\ImportPackage::class, $message);
        self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class)($message);
        $url = '/api/onec/v1/imports/';
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $client->request('GET', $url.$id, server: $headers);
        self::assertResponseIsSuccessful();
        $client->request('GET', $url.strtoupper($id).'/errors', server: $headers);
        self::assertResponseIsSuccessful();
        $response = json_decode($client->getInternalResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertNull($response['items'][0]['document']);
        self::assertSame('partial_snapshot', $response['items'][0]['code']);
    }

    public function testPublishedExamplesAreAcceptedWithoutKind(): void
    {
        $client = self::createClient();
        $user = UserBuilder::aUser()->build();
        $this->em()->persist($user);
        $this->em()->flush();
        $client->loginUser($user);
        $client->request('GET', '/api/doc');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('OneCBankStatementsV2', $client->getInternalResponse()->getContent());
        $client->request('GET', '/api/doc.json');
        self::assertResponseIsSuccessful();
        $api = $this->decode($client);
        $root = '/api/onec/v1/';
        $paths = $api['paths'];
        $handshake = $paths[$root.'handshake']['post'];
        $hello = $handshake['requestBody']['content']['application/json']['example'];
        self::assertSame('2.0', $hello['statement_schema_version'] ?? null);
        [, $token] = $this->connected($client, $hello['base_id']);
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $client->jsonRequest('POST', $root.'handshake', $hello, $headers);
        self::assertResponseIsSuccessful();
        self::assertSame('2.0', $this->decode($client)['settings']['statement_schema_version']);
        self::assertSame('2.0', $handshake['responses'][200]['content']['application/json']['example']['settings']['statement_schema_version']);

        $statements = $paths[$root.'bank-statements']['post'];
        $invoices = $paths[$root.'customer-invoices']['post'];
        self::assertSame([['OneCBearer' => []]], $statements['security']);
        self::assertSame([['OneCBearer' => []]], $invoices['security']);
        $media = $statements['requestBody']['content']['application/json'];
        self::assertSame(['#/components/schemas/OneCBankStatementsV2', '#/components/schemas/OneCBankStatements'], array_column($media['schema']['oneOf'], '$ref'));
        $examples = $media['examples'];
        $published = json_decode((string) file_get_contents(__DIR__.'/../../../src/OneC/Contract/v2/examples/bank_statements.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertEquals($published, $examples['v2']['value']);
        $payment = $examples['supplier']['value']['organizations'][0]['statements'][0]['operations'][0];
        self::assertSame('outgoing', $payment['direction']);
        self::assertSame(['supplier_invoice', 'supplier_invoice'], array_column(array_column($payment['allocations'], 'settlement_document'), 'type'));
        self::assertArrayHasKey('documents', $examples['v1']['value']);
        foreach ($examples as $example) {
            self::assertArrayNotHasKey('kind', $example['value']);
            $client->jsonRequest('POST', $root.'bank-statements', $example['value'], $headers);
            self::assertResponseIsSuccessful();
        }
        $invoice = $invoices['requestBody']['content']['application/json']['example'];
        self::assertArrayNotHasKey('kind', $invoice);
        $client->jsonRequest('POST', $root.'customer-invoices', $invoice, $headers);
        self::assertResponseIsSuccessful();
        foreach (['imports', 'imports/{id}', 'imports/{id}/errors'] as $path) {
            self::assertSame([['OneCBearer' => []]], $paths[$root.$path]['get']['security']);
        }
        self::assertTrue($paths[$root.'packages']['post']['deprecated']);
    }

    public function testImportMonitoringIsScopedAndSeparatesStorageFromProcessing(): void
    {
        [$client, $token, $base] = $this->connected();
        $id = Uuid::uuid7()->toString();
        $root = '/api/onec/v1/imports';
        $url = $root.'/'.$id;
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $client->request('GET', $root);
        self::assertResponseStatusCodeSame(401);
        $client->request('GET', $root, server: ['HTTP_AUTHORIZATION' => 'Bearer '.str_repeat('f', 64)]);
        self::assertResponseStatusCodeSame(401);
        $client->request('GET', $root.'?page=-1', server: $auth);
        self::assertResponseStatusCodeSame(422);
        $this->send($client, $token, $this->body($base, ['package_id' => $id, 'part' => 2]));
        $client->request('GET', $root, server: $auth);
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $read = static fn () => json_decode($client->getInternalResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($id, $read()['items'][0]['package_id']);
        self::assertSame('receiving', $read()['items'][0]['status']);
        $this->send($client, $token, $this->body($base, ['package_id' => $id]));
        $client->request('GET', $url, server: $auth);
        self::assertSame('queued', $read()['status']);
        self::assertSame(2, $read()['parts_received']);
        self::assertNull(json_decode($client->getInternalResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['result']);
        $connection = $this->em()->getConnection()->fetchAssociative('SELECT id, company_id FROM onec_connection WHERE base_id = ?', [$base]);
        self::assertIsArray($connection);
        $message = new \App\OneC\Message\ImportPackage($connection['company_id'], $connection['id'], $id);
        self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class)($message);
        $client->request('GET', $url, server: $auth);
        self::assertSame('completed_with_errors', $read()['status']);
        self::assertSame(2, $read()['result']['errors']);
        self::assertArrayNotHasKey('issues', $read()['result']);
        $client->request('GET', $url.'/errors', server: $auth);
        self::assertSame(2, $read()['total']);
        self::assertEquals(['part' => 2, 'document' => 1, 'code' => 'invalid_invoice'], $read()['items'][1]);
        self::assertFalse($read()['truncated']);
        $client->request('GET', $root.'?page=2', server: $auth);
        self::assertSame([], $read()['items']);
        [, $foreign] = $this->connected($client);
        $other = ['HTTP_AUTHORIZATION' => 'Bearer '.$foreign];
        $client->request('GET', $root, server: $other);
        self::assertSame([], $read()['items']);
        foreach ([$url, $url.'/errors'] as $path) {
            $client->request('GET', $path, server: $other);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testErrorSamplesAreBoundedAndLegacyCountsStayVisible(): void
    {
        [$client, $token, $base] = $this->connected();
        $id = Uuid::uuid7()->toString();
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $this->send($client, $token, $this->body($base, ['package_id' => $id, 'parts_total' => 1, 'documents' => array_fill(0, 101, null)]));
        $message = $this->pipeline()->getSent()[0]->getMessage();
        self::assertInstanceOf(\App\OneC\Message\ImportPackage::class, $message);
        self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class)($message);
        $url = '/api/onec/v1/imports/'.$id.'/errors';
        $client->request('GET', $url, server: $auth);
        $errors = json_decode($client->getInternalResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertTrue($errors['truncated']);
        self::assertSame(101, $errors['total']);
        self::assertCount(100, $errors['items']);
        $this->em()->getConnection()->executeStatement("UPDATE onec_package SET import_result = import_result - 'issues' WHERE package_id = ?", [$id]);
        $client->request('GET', $url, server: $auth);
        $legacy = json_decode($client->getInternalResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(101, $legacy['total']);
        self::assertTrue($legacy['truncated']);
        self::assertSame([], $legacy['items']);
    }

    public function testOnlyFinalFailureChangesImportStatusAndRedeliveryCanRecover(): void
    {
        [$client, $token, $base] = $this->connected();
        $id = Uuid::uuid7()->toString();
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $this->send($client, $token, $this->body($base, ['package_id' => $id, 'parts_total' => 1, 'documents' => []]));
        $envelope = $this->pipeline()->getSent()[0];
        $failure = new \Symfony\Component\Messenger\Event\WorkerMessageFailedEvent($envelope, 'async_pipeline', new \RuntimeException('private payload'));
        $subscriber = self::getContainer()->get(\App\OneC\MessageHandler\ImportFailureSubscriber::class);
        $retry = clone $failure;
        $retry->setForRetry();
        $subscriber->onFailure($retry);
        $url = '/api/onec/v1/imports/'.$id;
        $client->request('GET', $url, server: $auth);
        $read = static fn () => json_decode($client->getInternalResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('queued', $read()['status']);
        $subscriber->onFailure($failure);
        self::assertSame('false', $this->em()->getConnection()->fetchOne("SELECT result->>'success' FROM onec_exchange WHERE package_id = ?", [$id]));
        $client->request('GET', $url.'/errors', server: $auth);
        self::assertSame('failed', $read()['status']);
        self::assertSame('processing_failed', $read()['items'][0]['code']);
        self::assertStringNotContainsString('private payload', $client->getInternalResponse()->getContent());
        $message = $envelope->getMessage();
        self::assertInstanceOf(\App\OneC\Message\ImportPackage::class, $message);
        self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class)($message);
        $client->request('GET', $url, server: $auth);
        self::assertSame('completed', $read()['status']);
    }

    public function testResourceRoutesInferKindAndPreserveBytes(): void
    {
        [$client, $token, $base] = $this->connected();
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $invoice = '/api/onec/v1/customer-invoices';
        $statement = '/api/onec/v1/bank-statements';
        $id = Uuid::uuid7()->toString();
        $part = ['kind' => self::UNSET, 'package_id' => $id, 'parts_total' => 1, 'include_open_outside_period' => self::UNSET, 'documents' => []];
        $body = $this->body($base, $part);
        $client->request('POST', $invoice, content: 'bad');
        self::assertResponseStatusCodeSame(401);
        $client->request('POST', $invoice, server: $headers, content: $body);
        self::assertResponseIsSuccessful();
        $db = $this->em()->getConnection();
        self::assertSame(['kind' => 'invoices', 'sha256' => hash('sha256', $body)], $db->fetchAssociative('SELECT kind, sha256 FROM onec_package WHERE package_id = ?', [$id]));
        $client->request('POST', $invoice, server: $headers, content: $body);
        self::assertTrue(json_decode($client->getInternalResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['duplicate']);
        $client->request('POST', self::URL, server: $headers, content: $body);
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', $statement, server: $headers, content: $body);
        self::assertResponseStatusCodeSame(422);
        $part['balances'] = [['bank_account_guid' => Uuid::uuid7()->toString(), 'opening' => '0.00', 'closing' => '1.00']];
        $client->request('POST', $statement, server: $headers, content: $this->body($base, $part));
        self::assertResponseStatusCodeSame(409);
        $part['package_id'] = Uuid::uuid7()->toString();
        $client->request('POST', $invoice, server: $headers, content: $this->body($base, $part));
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', $statement, server: $headers, content: $this->body($base, ['kind' => 'invoices'] + $part));
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', $statement, server: $headers, content: $this->body($base, $part));
        self::assertResponseIsSuccessful();
        self::assertSame('bank_statements', $db->fetchOne('SELECT kind FROM onec_package WHERE package_id = ?', [$part['package_id']]));
    }

    public function testTotalsAreSeparatedByCurrencyAndUnknownPaymentDoesNotIncreaseDebt(): void
    {
        [$client, , $base] = $this->connected();
        $row = $this->em()->getConnection()->fetchAssociative('SELECT id, company_id FROM onec_connection WHERE base_id = ?', [$base]);
        self::assertIsArray($row);
        $registry = self::getContainer()->get(\App\Finance\Facade\CustomerInvoiceFacade::class);
        $docs = [];
        foreach ([['RUB', '40.00', true], ['RUB', null, true], ['USD', '110.00', true], ['USD', null, false]] as [$currency, $paid, $posted]) {
            $docs[] = (object) [
                'guid' => Uuid::uuid7()->toString(), 'organization_guid' => self::ORG, 'date' => '2026-10-01',
                'amount' => '100.00', 'paid_amount' => $paid, 'currency' => $currency,
                'posted' => $posted, 'deletion_mark' => false, 'due_date' => '2026-10-02', 'items' => [],
            ];
        }
        $this->em()->wrapInTransaction(fn () => $registry->applySnapshot($row['company_id'], 'onec', $row['id'], [self::ORG],
            '2026-10-01', '2026-10-31', '2026-11-01T10:00:00Z', [$docs], true));
        $page = $registry->page($row['company_id'], 'onec', $row['id'], '2026-10-03', '', false, 1);
        self::assertSame(4, $page['total']);
        $totals = array_column($page['totals'], null, 'currency');
        self::assertSame('200.00', $totals['RUB']['issued']);
        self::assertSame('60.00', $totals['RUB']['outstanding']);
        self::assertSame('60.00', $totals['RUB']['overdue']);
        self::assertSame(1, $totals['RUB']['unknown']);
        self::assertSame('100.00', $totals['USD']['issued']);
        self::assertSame(0, bccomp('0', $totals['USD']['outstanding'], 2));
        self::assertSame([], $registry->page(Uuid::uuid4()->toString(), 'onec', $row['id'], '2026-10-03', '', true, 1)['rows']);
    }

    public function testFullInvoiceSnapshotsReplaceItemsAndProtectAgainstLateOrIncompleteData(): void
    {
        [$client, $token, $base] = $this->connected();
        $db = $this->em()->getConnection();
        $connection = $db->fetchAssociative('SELECT id, company_id FROM onec_connection WHERE base_id = ?', [$base]);
        self::assertIsArray($connection);
        $invoice = json_decode((string) file_get_contents(__DIR__.'/../../../src/OneC/Contract/v1/examples/package_part.json'), true, flags: \JSON_THROW_ON_ERROR)['documents'][0];
        $apply = function (int $day, array $docs) use ($client, $token, $base, $connection): void {
            $id = Uuid::uuid7()->toString();
            $this->send($client, $token, $this->body($base, [
                'package_id' => $id, 'parts_total' => 1, 'documents' => $docs, 'warnings' => [],
                'include_open_outside_period' => self::UNSET,
                'snapshot_at' => sprintf('2026-12-%02dT10:00:00+03:00', $day),
            ]));
            self::assertResponseIsSuccessful();
            $handler = self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class);
            $handler(new \App\OneC\Message\ImportPackage($connection['company_id'], $connection['id'], $id));
        };
        $read = static fn () => $db->fetchAssociative('SELECT cancelled, payload FROM customer_invoice WHERE company_id = ? AND connection_id = ?', [$connection['company_id'], $connection['id']]);
        $apply(2, []);
        $apply(1, [$invoice]);
        self::assertFalse($read());
        $apply(3, [$invoice]);
        $row = $read();
        self::assertIsArray($row);
        self::assertCount(2, json_decode($row['payload'], true, flags: \JSON_THROW_ON_ERROR)['items']);
        $reordered = $invoice;
        [$goods, $service] = $invoice['items'];
        $reordered['items'] = [
            array_replace($service, ['line_no' => 1, 'nomenclature' => null]),
            array_replace($goods, ['line_no' => 2, 'quantity' => '1.00001', 'price' => '11.123450']),
            array_replace($goods, ['line_no' => 3]),
        ];
        $apply(4, [$reordered]);
        $apply(4, [$reordered]);
        $apply(4, [$invoice]);
        self::assertSame(1, $db->fetchOne("SELECT count(*) FROM onec_package WHERE connection_id = ? AND import_result->>'conflicts' = '1'", [$connection['id']]));
        $row = $read();
        self::assertIsArray($row);
        $stored = json_decode($row['payload'], true, flags: \JSON_THROW_ON_ERROR)['items'];
        self::assertSame([1, 2, 3], array_column($stored, 'line_no'));
        self::assertNull($stored[0]['nomenclature']);
        self::assertSame($service['content'], $stored[0]['content']);
        self::assertSame('11.123450', $stored[1]['price']);
        self::assertSame('1.00001', $stored[1]['quantity']);
        self::assertSame($stored[1]['nomenclature'], $stored[2]['nomenclature']);
        $changed = $invoice;
        $changed['items'] = [$invoice['items'][1]];
        $apply(5, [$changed]);
        $apply(4, [$invoice]);
        $invalid = $invoice;
        $invalid['items'] = null;
        $apply(6, [$invalid]);
        $invalid['guid'] = Uuid::uuid4()->toString();
        $apply(7, [$invalid]);
        $row = $read();
        self::assertIsArray($row);
        self::assertFalse($row['cancelled']);
        $items = json_decode($row['payload'], true, flags: \JSON_THROW_ON_ERROR)['items'];
        self::assertCount(1, $items);
        self::assertSame('24000.00', $items[0]['price']);
        $other = array_replace($invoice, ['guid' => Uuid::uuid4()->toString()]);
        $id = Uuid::uuid7()->toString();
        foreach ([1, 2] as $part) {
            $this->send($client, $token, $this->body($base, [
                'package_id' => $id, 'part' => $part, 'parts_total' => 2, 'include_open_outside_period' => false, 'documents' => [$other], 'warnings' => [],
                'snapshot_at' => '2026-12-08T10:00:00+03:00',
            ]));
            self::assertResponseIsSuccessful();
        }
        self::getContainer()->get(\App\OneC\MessageHandler\ImportPackageHandler::class)(new \App\OneC\Message\ImportPackage($connection['company_id'], $connection['id'], $id));
        self::assertSame('1', $db->fetchOne("SELECT import_result->>'errors' FROM onec_package WHERE package_id = ? AND part = 1", [$id]));
        self::assertFalse($db->fetchOne('SELECT cancelled FROM customer_invoice WHERE connection_id = ? AND external_id = ?', [$connection['id'], $invoice['guid']]));
        $apply(9, []);
        $row = $read();
        self::assertIsArray($row);
        self::assertTrue($row['cancelled']);
        $apply(11, []);
        self::assertSame('2026-12-11', $db->fetchOne('SELECT snapshot_at::date FROM customer_invoice WHERE connection_id = ? AND external_id = ?', [$connection['id'], $invoice['guid']]));
    }

    private function pipeline(): \Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async_pipeline');
        self::assertInstanceOf(\Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport::class, $transport);

        return $transport;
    }

    public function testOnlyCompleteStatementIsQueuedAndBalancesMustMatch(): void
    {
        [$client, $token, $base] = $this->connected();
        $part = [
            'kind' => 'bank_statements', 'package_id' => Uuid::uuid7()->toString(),
            'include_open_outside_period' => self::UNSET, 'documents' => [],
            'balances' => [['bank_account_guid' => Uuid::uuid7()->toString(), 'opening' => '100.00', 'closing' => '100.00']],
        ];
        $this->send($client, $token, $this->body($base, $part));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->pipeline()->getSent());
        $part['part'] = 2;
        $changed = $part;
        $changed['balances'][0]['closing'] = '200.00';
        $this->send($client, $token, $this->body($base, $changed));
        self::assertResponseStatusCodeSame(409);
        $this->send($client, $token, $this->body($base, $part));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->pipeline()->getSent());
        self::assertTrue($this->send($client, $token, $this->body($base, $part))['duplicate']);
        self::assertCount(0, $this->pipeline()->getSent());
    }

    public function testPartIsStoredOnceAndRepeatReturnsSameAnswer(): void
    {
        [$client, $token, $baseId] = $this->connected();
        $body = $this->body($baseId);

        $first = $this->send($client, $token, $body);
        self::assertResponseIsSuccessful();
        $package = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['accepted' => true, 'package_id' => $package['package_id'], 'part' => 1, 'status' => 'stored', 'duplicate' => false], $first);

        $db = $this->em()->getConnection();
        $row = $db->fetchAssociative('SELECT storage_path, sha256, byte_size, document_count, parts_total, warnings, snapshot_at FROM onec_package WHERE package_id = ?', [$package['package_id']]);
        self::assertIsArray($row);
        self::assertSame(hash('sha256', $body), $row['sha256']);
        self::assertSame(\strlen($body), $row['byte_size']);
        self::assertSame(1, $row['document_count']);
        self::assertSame(2, $row['parts_total']);
        self::assertSame(['Документ не найден'], json_decode($row['warnings'], true));
        self::assertTrue($db->fetchOne("SELECT snapshot_at = TIMESTAMPTZ '2026-11-20 06:00:00+00' FROM onec_package WHERE package_id = ?", [$package['package_id']]));
        $connectionId = $db->fetchOne('SELECT id FROM onec_connection WHERE base_id = ?', [$baseId]);
        self::assertSame(\sprintf('onec/%s/invoices/2026/11/%s/1-%s.json.gz', $connectionId, $package['package_id'], hash('sha256', $body)), $row['storage_path']);
        $storage = static::getContainer()->get(ObjectStorageInterface::class);
        self::assertSame($body, gzdecode($storage->read($row['storage_path'])));
        self::assertNotNull($db->fetchOne('SELECT last_success_at FROM onec_connection WHERE base_id = ?', [$baseId]));

        $repeat = $this->send($client, $token, $body);
        self::assertResponseIsSuccessful();
        self::assertSame(array_replace($first, ['duplicate' => true]), $repeat);
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM onec_package WHERE package_id = ?', [$package['package_id']]));

        $changed = $this->body($baseId, ['package_id' => $package['package_id'], 'comment' => 'другое тело']);
        $this->send($client, $token, $changed);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('package_conflict', $this->error($client));
        self::assertSame($body, gzdecode($storage->read($row['storage_path'])));
        self::assertFalse($storage->exists(\dirname($row['storage_path']).'/1-'.hash('sha256', $changed).'.json.gz'));

        $second = $this->body($baseId, ['package_id' => $package['package_id'], 'part' => 2]);
        $this->send($client, $token, $second);
        self::assertResponseIsSuccessful();
        $mismatch = $this->body($baseId, ['package_id' => $package['package_id'], 'part' => 3, 'parts_total' => 3]);
        $this->send($client, $token, $mismatch);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('package_conflict', $this->error($client));
        self::assertFalse($storage->exists(\dirname($row['storage_path']).'/3-'.hash('sha256', $mismatch).'.json.gz'));

        // Отличается только snapshot_at.
        $other = Uuid::uuid7()->toString();
        $this->send($client, $token, $this->body($baseId, ['package_id' => $other]));
        self::assertResponseIsSuccessful();
        $this->send($client, $token, $this->body($baseId, ['package_id' => $other, 'part' => 2, 'snapshot_at' => '2026-11-20T09:00:01+03:00']));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('package_conflict', $this->error($client));
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM onec_package WHERE package_id = ?', [$other]));
    }

    public function testEnvelopeIsValidated(): void
    {
        [$client, $token, $baseId] = $this->connected();
        foreach ([
            ['kind' => 'bank_statements'],
            ['package_id' => 'not-a-uuid'],
            ['part' => 3],
            ['part' => 0],
            ['period_from' => '2026-12-01'],
            ['period_to' => '2026-02-30'],
            ['documents' => null],
            ['documents' => array_fill(0, 501, [])],
            ['include_open_outside_period' => 'yes'],
            ['parts_total' => 10001],
            ['parts_total' => 3000000000],
            ['period_from' => "2026-11-01\0"],
            ['warnings' => ["\0"]],
            ['snapshot_at' => null],
            ['snapshot_at' => '2026-11-20 09:00:00'],
            ['snapshot_at' => '2026-11-20T09:00:00'],
            ['snapshot_at' => '2026-02-30T09:00:00+03:00'],
            ['snapshot_at' => '2026-11-20T09:00:00+03:99'],
            ['snapshot_at' => '2026-11-20T09:00:00+24:00'],
            ['snapshot_at' => (new \DateTimeImmutable('+2 days'))->format(\DATE_ATOM)],
            ['organization_guids' => self::UNSET],
            ['organization_guids' => null],
            ['organization_guids' => []],
            ['organization_guids' => ['not-a-uuid']],
            ['organization_guids' => [self::ORG, self::ORG]],
            ['organization_guids' => [self::ORG, strtoupper(self::ORG)]],
            ['organization_guids' => array_fill(0, 1001, self::ORG)],
            ['organization_guids' => ['guid' => self::ORG]],
        ] as $override) {
            $this->send($client, $token, $this->body($baseId, $override));
            self::assertResponseStatusCodeSame(422, json_encode($override, \JSON_THROW_ON_ERROR));
            self::assertSame('invalid_package', $this->error($client));
        }
        $client->request('POST', self::URL, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: '{');
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', self::URL, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: str_repeat(' ', 10 * 1024 * 1024 + 1));
        self::assertResponseStatusCodeSame(413);
        $this->send($client, $token, $this->body($baseId, ['unknown_field' => array_fill(0, 200001, 0)]));
        self::assertResponseStatusCodeSame(413);
        $this->send($client, str_repeat('0', 64), str_repeat(' ', 10 * 1024 * 1024 + 1));
        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM onec_package p JOIN onec_connection c ON c.id = p.connection_id WHERE c.base_id = ?', [$baseId]));
    }

    public function testOrganizationsMustAllowExport(): void
    {
        [$client, $token, $baseId] = $this->connected(allowExport: false);
        $db = $this->em()->getConnection();
        $connectionId = $db->fetchOne('SELECT id FROM onec_connection WHERE base_id = ?', [$baseId]);
        $storage = static::getContainer()->get(ObjectStorageInterface::class);

        foreach ([[self::ORG], [self::ORG, Uuid::uuid4()->toString()]] as $guids) {
            $body = $this->body($baseId, ['organization_guids' => $guids]);
            $this->send($client, $token, $body);
            self::assertResponseStatusCodeSame(422);
            self::assertSame('invalid_package', $this->error($client));
            self::assertStringContainsString(self::ORG, $this->decode($client)['message']);
            $packageId = json_decode($body, true, flags: \JSON_THROW_ON_ERROR)['package_id'];
            self::assertFalse($storage->exists(\sprintf('onec/%s/invoices/2026/11/%s/1-%s.json.gz', $connectionId, $packageId, hash('sha256', $body))));
        }
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM onec_package WHERE connection_id = ?', [$connectionId]));

        $db->executeStatement('UPDATE onec_organization SET export_allowed = TRUE WHERE connection_id = ?', [$connectionId]);
        $unknown = Uuid::uuid4()->toString();
        $this->send($client, $token, $this->body($baseId, ['organization_guids' => [self::ORG, $unknown]]));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($unknown, $this->decode($client)['message']);

        $body = $this->body($baseId, ['organization_guids' => [self::ORG2, self::ORG]]);
        $packageId = json_decode($body, true, flags: \JSON_THROW_ON_ERROR)['package_id'];
        $this->send($client, $token, $body);
        self::assertResponseIsSuccessful();
        self::assertSame([self::ORG, self::ORG2], json_decode((string) $db->fetchOne('SELECT organization_guids FROM onec_package WHERE package_id = ?', [$packageId]), true));

        // Части одной выгрузки совпадают и по organization_guids.
        $this->send($client, $token, $this->body($baseId, ['package_id' => $packageId, 'part' => 2, 'organization_guids' => [self::ORG]]));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('package_conflict', $this->error($client));
        $this->send($client, $token, $this->body($baseId, ['package_id' => $packageId, 'part' => 2, 'organization_guids' => [self::ORG, self::ORG2]]));
        self::assertResponseIsSuccessful();

        // Разрешение сняли: повтор принятой части — тот же ответ, новая часть — 422.
        $db->executeStatement('UPDATE onec_organization SET export_allowed = FALSE WHERE connection_id = ? AND guid = ?', [$connectionId, self::ORG2]);
        $repeat = $this->send($client, $token, $body);
        self::assertResponseIsSuccessful();
        self::assertTrue($repeat['duplicate']);
        $this->send($client, $token, $this->body($baseId, ['organization_guids' => [self::ORG, self::ORG2]]));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::ORG2, $this->decode($client)['message']);
        self::assertStringNotContainsString(self::ORG, $this->decode($client)['message']);
        self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM onec_package WHERE connection_id = ?', [$connectionId]));
    }

    public function testRawPathUsesKindAndUtcMonthOfSnapshot(): void
    {
        [$client, $token, $baseId] = $this->connected();
        $body = $this->body($baseId, ['snapshot_at' => '2026-11-01T01:30:00+03:00', 'part' => 2]);
        $this->send($client, $token, $body);
        self::assertResponseIsSuccessful();
        $db = $this->em()->getConnection();
        $packageId = json_decode($body, true, flags: \JSON_THROW_ON_ERROR)['package_id'];
        $connectionId = $db->fetchOne('SELECT id FROM onec_connection WHERE base_id = ?', [$baseId]);
        self::assertSame(
            \sprintf('onec/%s/invoices/2026/10/%s/2-%s.json.gz', $connectionId, $packageId, hash('sha256', $body)),
            $db->fetchOne('SELECT storage_path FROM onec_package WHERE package_id = ?', [$packageId]),
        );
    }

    public function testTokenBaseAndSupportAreChecked(): void
    {
        [$client, $token, $baseId] = $this->connected();
        $this->send($client, str_repeat('0', 64), $this->body($baseId));
        self::assertResponseStatusCodeSame(401);
        self::assertSame('invalid_token', $this->error($client));
        $client->request('POST', self::URL, content: $this->body($baseId));
        self::assertResponseStatusCodeSame(401);

        $this->send($client, $token, $this->body(Uuid::uuid4()->toString()));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('base_conflict', $this->error($client));

        [, $fresh] = $this->connection($client);
        $this->send($client, $fresh, $this->body($baseId));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('base_conflict', $this->error($client));

        $client->jsonRequest('POST', '/api/onec/v1/handshake', $this->handshake($baseId, '2.0.66.1'), ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        self::assertSame('unsupported', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['support']['level']);
        $this->send($client, $token, $this->body($baseId));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('unsupported', $this->error($client));
    }

    public function testCompaniesAreIsolated(): void
    {
        [$client, $token, $baseId] = $this->connected();
        [, $foreignToken, $foreignBase] = $this->connected($client, $baseId);
        self::assertSame($baseId, $foreignBase);
        $body = $this->body($baseId);
        $this->send($client, $token, $body);
        self::assertResponseIsSuccessful();
        $this->send($client, $foreignToken, $body);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->decode($client)['duplicate']);
        $packageId = json_decode($body, true, flags: \JSON_THROW_ON_ERROR)['package_id'];
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT COUNT(DISTINCT connection_id) FROM onec_package WHERE package_id = ?', [$packageId]));
    }

    public function testRateLimit(): void
    {
        [$client, $token, $baseId] = $this->connected();
        $id = $this->em()->getConnection()->fetchOne('SELECT id FROM onec_connection WHERE token_hash = ?', [hash('sha256', $token)]);
        $limiter = static::getContainer()->get('limiter.onec_packages')->create($id);
        $limiter->reset();
        $limiter->consume(120);
        $this->send($client, $token, $this->body($baseId));
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('Retry-After', '60');
    }

    /** @return array{KernelBrowser, string, string} */
    private function connected(?KernelBrowser $client = null, ?string $baseId = null, bool $allowExport = true): array
    {
        [$client, $token] = $this->connection($client);
        $baseId ??= Uuid::uuid4()->toString();
        $client->jsonRequest('POST', '/api/onec/v1/handshake', $this->handshake($baseId), ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        if ($allowExport) {
            $this->em()->getConnection()->executeStatement(
                'UPDATE onec_organization SET export_allowed = TRUE WHERE connection_id = (SELECT id FROM onec_connection WHERE token_hash = ?)',
                [hash('sha256', $token)],
            );
        }

        return [$client, $token, $baseId];
    }

    /** @return array{KernelBrowser, string} */
    private function connection(?KernelBrowser $client = null): array
    {
        $client ??= self::createClient();
        $ownerId = Uuid::uuid7()->toString();
        $owner = UserBuilder::aUser()->withId($ownerId)->withEmail($ownerId.'@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);
        $this->em()->flush();
        $token = static::getContainer()->get(CreateConnectionAction::class)(Uuid::uuid7()->toString(), (string) $company->getId(), $ownerId, 'База');

        return [$client, $token];
    }

    /** @return array<string, mixed> */
    private function handshake(string $baseId, string $configVersion = '3.0.1.1'): array
    {
        return [
            'base_id' => $baseId,
            'config_name' => 'БухгалтерияПредприятия',
            'config_version' => $configVersion,
            'platform_version' => '8.3',
            'processor_version' => '1.0',
            'organizations' => [
                ['guid' => self::ORG, 'name' => 'ООО Ромашка', 'inn' => null, 'kpp' => null],
                ['guid' => self::ORG2, 'name' => 'ООО Лютик', 'inn' => null, 'kpp' => null],
            ],
        ];
    }

    /** @param array<string, mixed> $override */
    private function body(string $baseId, array $override = []): string
    {
        return json_encode(array_filter(array_replace([
            'package_id' => Uuid::uuid7()->toString(),
            'base_id' => $baseId,
            'kind' => 'invoices',
            'processor_version' => '1.0',
            'period_from' => '2026-11-01',
            'period_to' => '2026-11-30',
            'include_open_outside_period' => true,
            'part' => 1,
            'parts_total' => 2,
            'snapshot_at' => '2026-11-20T09:00:00+03:00',
            'warnings' => ['Документ не найден'],
            'documents' => [['guid' => Uuid::uuid4()->toString(), 'type' => 'customer_invoice', 'amount' => '100.00']],
            'organization_guids' => [self::ORG],
            'unknown_field' => 'игнорируется',
        ], $override), static fn (mixed $value): bool => self::UNSET !== $value), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    private function send(KernelBrowser $client, string $token, string $body): array
    {
        $client->request('POST', self::URL, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: $body);

        return $this->decode($client);
    }

    /** @return array<string, mixed> */
    private function decode(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function error(KernelBrowser $client): string
    {
        return $this->decode($client)['error'];
    }
}
