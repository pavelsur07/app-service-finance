<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;

final class MoneyAccountNewControllerTest extends WebTestCaseBase
{
    public function testNewAndEditFormsUseAccountDesign(): void
    {
        $client = static::createClient();

        $user = UserBuilder::aUser()->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();

        $em = $this->em();
        $em->persist($user);
        $em->persist($company);
        $em->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $account = new MoneyAccount(\Ramsey\Uuid\Uuid::uuid7()->toString(), $company, MoneyAccountType::BANK, 'Банк', 'KZT');
        $account->setBankMeta(['auth' => ['key' => 'private-test-marker']]);
        $em->persist($account);
        $em->flush();
        $crawler = $client->request('GET', '/accounts/'.$account->getId().'/edit');
        self::assertResponseIsSuccessful();
        $props = json_decode((string) $crawler->filter('[data-island="money-accounts"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame($account->getId(), $props['editId']);
        self::assertContains('KZT', $props['currencies']);
        self::assertCount(4, $props['types']);
        self::assertStringNotContainsString('private-test-marker', $crawler->html());
        $client->request('GET', '/api/cash/accounts');
        self::assertStringNotContainsString('private-test-marker', (string) $client->getResponse()->getContent());
    }
}
