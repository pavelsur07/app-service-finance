<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Company\Facade\CompanyModules;
use App\Tests\Support\Spa\SpaWebTestCase;

final class CompanyModulesTest extends SpaWebTestCase
{
    public function testDefaultsIsolationAndOwnerAccess(): void
    {
        $client = self::createClient();
        $owner = $this->user(['ROLE_COMPANY_OWNER']);
        $id = (string) $this->company($owner, 'Первый')->getId();
        $other = (string) $this->company($owner, 'Другой')->getId();
        $modules = new CompanyModules($this->em()->getConnection());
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
