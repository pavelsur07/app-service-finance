<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

final class MoneyAccountNewPageTest extends WebTestCaseBase
{
    public function testNewPageOpensIsland(): void
    {
        $client = static::createClient();
        $owner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('money-account-new@example.test')->withRoles(['ROLE_COMPANY_OWNER'])->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);
        $this->em()->flush();

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', (string) $company->getId());
        $crawler = $client->request('GET', '/accounts/new');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[data-money-account-form]'));
        $props = json_decode((string) $crawler->filter('[data-island="money-accounts"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertTrue($props['create']);
        self::assertTrue($props['canWrite']);
        self::assertNotEmpty($props['csrfToken']);
    }
}
