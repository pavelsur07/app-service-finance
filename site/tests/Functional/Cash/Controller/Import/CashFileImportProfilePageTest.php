<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller\Import;

use App\Cash\Entity\Import\CashFileImportProfile;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Cash\CashImportApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/** Список профилей импорта: только своя компания; страница — оболочка острова. */
final class CashFileImportProfilePageTest extends WebTestCaseBase
{
    use CashImportApi;

    public function testListContainsOnlyOwnProfiles(): void
    {
        $client = static::createClient();
        $owner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('import-profiles-owner@example.test')->withRoles(['ROLE_COMPANY_OWNER'])->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($owner)->build();
        $stranger = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('import-profiles-stranger@example.test')->build();
        $otherCompany = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($stranger)->build();
        $own = new CashFileImportProfile(Uuid::uuid7()->toString(), $company, 'Выписка Сбера');
        $foreign = new CashFileImportProfile(Uuid::uuid7()->toString(), $otherCompany, 'Чужой профиль');
        foreach ([$owner, $company, $stranger, $otherCompany, $own, $foreign] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->em()->clear();

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', (string) $company->getId());
        $list = $this->ok($client, 'GET', '/api/cash/import/profiles');
        self::assertSame(['Выписка Сбера'], array_column($list['items'], 'name'));
        self::assertSame(1, $list['total']);

        $crawler = $client->request('GET', '/cash/import/file/profiles');
        self::assertResponseIsSuccessful();
        self::assertSame('profiles', $crawler->filter('[data-island="cash-import-pages"]')->attr('data-page'));
        self::assertStringNotContainsString('Чужой профиль', (string) $client->getResponse()->getContent());
    }
}
