<?php

declare(strict_types=1);

namespace App\Tests\Integration\Company;

use App\Company\Application\LinkAccountsAction;
use App\Company\Application\PartnerAccessAction;
use App\Company\Facade\PartnerAccessFacade;
use App\Company\Security\AccessLevel;
use App\Company\Service\InviteTokenService;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PartnerConcurrencyTest extends WebTestCaseBase
{
    /** Independent connections outside DAMA operate only in a disposable schema. */
    public function testOverlappingLinksAndConsentChanges(): void
    {
        self::bootKernel();
        $params = $this->em()->getConnection()->getParams();
        $params['driverClass'] = Driver::class;
        unset($params['wrapperClass']);
        $first = DriverManager::getConnection($params);
        $second = DriverManager::getConnection($params);
        $schema = 'partner_race_'.bin2hex(random_bytes(6));
        $first->executeStatement('CREATE SCHEMA '.$schema);
        try {
            foreach ([$first, $second] as $db) {
                $db->executeStatement('SET search_path TO '.$schema);
                $db->executeStatement("SET lock_timeout='150ms'");
            }
            foreach (['partner_proposal', 'partner_invite', 'owner_account', 'partner_history', 'partner_contract', 'partner_scope', 'partner_assignment', 'account_member'] as $table) {
                $first->executeStatement("CREATE TABLE $table (LIKE public.$table INCLUDING DEFAULTS INCLUDING INDEXES)");
            }
            $first->executeStatement('ALTER TABLE partner_scope ADD FOREIGN KEY (client_id) REFERENCES partner_contract (client_id) ON DELETE CASCADE');
            $first->executeStatement('CREATE TABLE companies(id UUID PRIMARY KEY,user_id UUID,account_id UUID,deletion_requested_at TIMESTAMP)');
            $first->executeStatement('CREATE TABLE "user"(id UUID PRIMARY KEY,email TEXT)');
            $partner = Uuid::uuid7()->toString();
            $client = Uuid::uuid7()->toString();
            $company = Uuid::uuid7()->toString();
            $scope = Uuid::uuid7()->toString();
            $consent = Uuid::uuid7()->toString();
            $first->insert('companies', ['id' => $company, 'user_id' => $client]);
            $link = new LinkAccountsAction($first);
            $other = new LinkAccountsAction($second);
            $snapshot = $other->report()['snapshot'];
            $first->beginTransaction();
            self::assertSame(1, $link(1, $snapshot, $partner));
            $this->blocked(fn () => $other(1, $snapshot, $partner));
            $first->commit();
            self::assertNull($other(1, $snapshot, $partner));
            self::assertSame($partner, $second->fetchOne("SELECT actor_id FROM partner_history WHERE event='admin_link'"));
            $first->insert('owner_account', ['owner_id' => $partner, 'outsourcer' => 1]);
            $first->insert('partner_contract', ['client_id' => $client, 'partner_id' => $partner, 'consent_id' => $consent, 'suspended' => 0]);
            $first->insert('partner_scope', ['client_id' => $client, 'company_id' => $company, 'id' => $scope, 'permission' => 'write']);
            $assignment = ['scope' => $scope, 'consent' => $consent, 'employee' => $partner, 'permission' => 'write', 'version' => 1];
            $manager = new PartnerAccessAction($first, new InviteTokenService());
            $owner = new PartnerAccessAction($second, new InviteTokenService());
            $first->beginTransaction();
            $manager->batch($partner, [$assignment]);
            $this->blocked(fn () => $owner->change($client, 'update', $assignment, [$company => 'read'], null));
            $first->commit();
            try {
                $owner->change($client, 'update', $assignment, [$company => 'read'], null);
                self::fail('Устаревшее согласие принято');
            } catch (ConflictHttpException $error) {
                self::assertSame(409, $error->getStatusCode());
            }
            $access = new PartnerAccessFacade($first, true);
            $first->beginTransaction();
            self::assertSame(AccessLevel::WRITE, $access->level($partner, $company, $scope, true));
            $this->blocked(fn () => $owner->revoke($client, 'revoke', $consent));
            $first->commit();
            $owner->revoke($client, 'revoke', $consent);
            self::assertSame(AccessLevel::NONE, $access->level($partner, $company, $scope));
            $first->insert('"user"', ['id' => $partner, 'email' => 'partner@example.test']);
            $first->insert('"user"', ['id' => $client, 'email' => 'client@example.test']);
            $owner->propose($client, 'partner@example.test', [$company => 'read'], null);
            $proposal = $first->fetchOne('SELECT id FROM partner_proposal');
            $first->beginTransaction();
            $manager->decide($partner, $proposal, 'approve');
            $this->blocked(fn () => $owner->decide($client, $proposal, 'withdraw'));
            $first->commit();
            self::assertSame(1, $second->fetchOne('SELECT count(*) FROM partner_contract'));
            self::assertSame(0, $second->fetchOne('SELECT count(*) FROM partner_proposal'));
        } finally {
            foreach ([$first, $second] as $connection) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
            }
            $first->executeStatement('DROP SCHEMA '.$schema.' CASCADE');
            $first->close();
            $second->close();
        }
    }

    private function blocked(callable $run): void
    {
        try {
            $run();
            self::fail('Ожидалась блокировка строки');
        } catch (DriverException $error) {
            self::assertSame('55P03', $error->getSQLState());
        }
    }
}
