<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Company\Facade\CompanyModules;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\MoySklad\MoySkladConnectionBuilder;
use App\Tests\Support\Spa\SpaWebTestCase;
use Ramsey\Uuid\Uuid;

final class CompanyModulesTest extends SpaWebTestCase
{
    public function testOnlyPreviouslyActiveConnectionsResume(): void
    {
        self::createClient();
        $owner = $this->user();
        $company = $this->company($owner, 'Интеграции');
        $id = (string) $company->getId();
        $actor = (string) $owner->getId();
        $market = new MarketplaceConnection(Uuid::uuid7()->toString(), $company, MarketplaceType::WILDBERRIES);
        $market->setApiKey('test-key');
        $this->em()->persist($market);
        foreach ([1, 2] as $i) {
            $connection = MoySkladConnectionBuilder::aConnection()->withIndex($i)->withCompanyId($id)->build();
            $connection->setName('Склад '.$i);
            $connection->setIsActive(1 === $i);
            $this->em()->persist($connection);
        }
        $this->em()->flush();
        $db = $this->em()->getConnection();
        $modules = static::getContainer()->get(CompanyModules::class);
        $modules->replace($id, ['marketplace', 'moysklad'], $actor);
        $modules->replace($id, ['marketplace', 'moysklad'], $actor);
        self::assertFalse($db->fetchOne('SELECT is_active FROM marketplace_connections WHERE company_id = ?', [$id]));
        self::assertSame(0, $db->fetchOne('SELECT count(*) FROM moysklad_connections WHERE company_id = ? AND is_active', [$id]));
        $modules->replace($id, [], $actor);
        self::assertTrue($db->fetchOne('SELECT is_active FROM marketplace_connections WHERE company_id = ?', [$id]));
        self::assertSame(1, $db->fetchOne('SELECT count(*) FROM moysklad_connections WHERE company_id = ? AND is_active', [$id]));
    }

    public function testDefaultsIsolationAndOwnerAccess(): void
    {
        $client = self::createClient();
        $owner = $this->user(['ROLE_COMPANY_OWNER']);
        $id = (string) $this->company($owner, 'Первый')->getId();
        $other = (string) $this->company($owner, 'Другой')->getId();
        $modules = static::getContainer()->get(CompanyModules::class);
        self::assertSame([], $modules->disabled($id));
        $modules->replace($id, ['marketplace'], (string) $owner->getId());
        self::assertSame([], $modules->disabled($other));
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $id);
        $client->request('GET', '/marketplace');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/moy-sklad/connections');
        self::assertResponseIsSuccessful();
        $modules->replace($id, ['moysklad', 'loans', 'deals', 'onec'], (string) $owner->getId());
        foreach (['/loans', '/deals', '/onec/connections', '/moy-sklad/connections'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }
        $modules->replace($id, [], (string) $owner->getId());
        $client->request('GET', '/loans');
        self::assertResponseIsSuccessful();
    }
}
