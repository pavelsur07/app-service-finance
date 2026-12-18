<?php

declare(strict_types=1);

namespace App\Tests\Functional\Marketplace\Controller;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Repository\MarketplaceConnectionRepository;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Название магазина: задаётся при создании и в настройках, показывается на странице подключений. */
final class MarketplaceConnectionNameTest extends WebTestCaseBase
{
    public function testCreateSavesNameAndPageShowsIt(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $this->loginWithActiveCompany($client, $user, $company);
        $client->getContainer()->set('http_client', new MockHttpClient(static fn (): MockResponse => new MockResponse('{}', ['http_code' => 200])));

        $client->request('POST', '/marketplace/connection/create', [
            '_token' => $this->csrfToken($client, 'marketplace_connection_create'),
            'marketplace' => MarketplaceType::OZON->value,
            'name' => '  Ozon — основной  ',
            'api_key' => 'api-key',
            'client_id' => 'client-id',
        ]);

        self::assertResponseRedirects('/marketplace/connections');
        $connection = $this->onlyConnection($company);
        self::assertSame('Ozon — основной', $connection->getName());

        $crawler = $client->request('GET', '/marketplace/connections');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ozon — основной', $crawler->filter('[data-marketplace-connections]')->text());
    }

    public function testCreateWithTooLongNameIsRefusedWithoutSaving(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $this->loginWithActiveCompany($client, $user, $company);

        $client->request('POST', '/marketplace/connection/create', [
            '_token' => $this->csrfToken($client, 'marketplace_connection_create'),
            'marketplace' => MarketplaceType::OZON->value,
            'name' => str_repeat('я', MarketplaceConnection::NAME_MAX_LENGTH + 1),
            'api_key' => 'api-key',
            'client_id' => 'client-id',
        ]);

        self::assertResponseRedirects('/marketplace/connections');
        $client->followRedirect();
        self::assertStringContainsString('не длиннее 100 символов', $client->getResponse()->getContent() ?: '');
        self::assertSame([], $this->repository()->findByCompany($company));
    }

    public function testSettingsRenameAndClearName(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $connection = $this->seedConnection($company);
        $this->loginWithActiveCompany($client, $user, $company);
        $url = sprintf('/marketplace/connection/%s/edit', $connection->getId());
        $token = $this->csrfToken($client, 'marketplace_connection_edit'.$connection->getId());

        $client->request('POST', $url, ['_token' => $token, 'name' => 'Склад Казань', 'project_direction_id' => '']);
        self::assertResponseRedirects('/marketplace/connections');
        self::assertSame('Склад Казань', $this->onlyConnection($company)->getName());

        $crawler = $client->request('GET', $url);
        self::assertSame('Склад Казань', $crawler->filter('input[name="name"]')->attr('value'));

        $client->request('POST', $url, ['_token' => $token, 'name' => ' ', 'project_direction_id' => '']);
        self::assertNull($this->onlyConnection($company)->getName());
    }

    public function testSettingsRefuseTooLongNameAndKeepOldOne(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $connection = $this->seedConnection($company);
        $connection->rename('Старое');
        $this->em()->flush();
        $this->loginWithActiveCompany($client, $user, $company);

        $client->request('POST', sprintf('/marketplace/connection/%s/edit', $connection->getId()), [
            '_token' => $this->csrfToken($client, 'marketplace_connection_edit'.$connection->getId()),
            'name' => str_repeat('я', MarketplaceConnection::NAME_MAX_LENGTH + 1),
            'project_direction_id' => '',
        ]);

        self::assertResponseRedirects(sprintf('/marketplace/connection/%s/edit', $connection->getId()));
        self::assertSame('Старое', $this->onlyConnection($company)->getName());
    }

    /** У рекламы рядом с Seller название не показывается — и не редактируется. */
    public function testAdsNextToSellerHaveNoNameField(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $seller = $this->seedConnection($company);
        $seller->rename('Магазин');
        $ads = new MarketplaceConnection(Uuid::uuid4()->toString(), $company, MarketplaceType::OZON, \App\Marketplace\Enum\MarketplaceConnectionType::PERFORMANCE);
        $ads->setApiKey('secret');
        $this->em()->persist($ads);
        $this->em()->flush();
        $this->loginWithActiveCompany($client, $user, $company);
        $url = sprintf('/marketplace/connection/%s/edit', $ads->getId());

        $crawler = $client->request('GET', $url);
        self::assertCount(0, $crawler->filter('input[name="name"]'));

        $client->request('POST', $url, ['_token' => $this->csrfToken($client, 'marketplace_connection_edit'.$ads->getId()), 'name' => 'Другое', 'project_direction_id' => '']);
        self::assertResponseRedirects('/marketplace/connections');
        $this->em()->clear();
        self::assertNull($this->repository()->findByIdAndCompany($ads->getId(), $this->em()->find(Company::class, $company->getId()) ?? $company)?->getName());
    }

    /** Чужое подключение по прямой ссылке не переименовать. */
    public function testForeignConnectionCannotBeRenamed(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $otherOwner = UserBuilder::aUser()->withIndex(2)->withEmail('conn-name-other@test.local')->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($otherOwner)->build();
        $this->em()->persist($otherOwner);
        $this->em()->persist($otherCompany);
        $foreign = $this->seedConnection($otherCompany);
        $this->loginWithActiveCompany($client, $user, $company);

        $client->request('POST', sprintf('/marketplace/connection/%s/edit', $foreign->getId()), [
            '_token' => $this->csrfToken($client, 'marketplace_connection_edit'.$foreign->getId()),
            'name' => 'Взлом',
        ]);

        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->onlyConnection($otherCompany)->getName());
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function seedUserAndCompany(): array
    {
        $user = UserBuilder::aUser()->withEmail('conn-name@test.local')->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();

        return [$user, $company];
    }

    private function seedConnection(Company $company): MarketplaceConnection
    {
        $connection = new MarketplaceConnection(Uuid::uuid4()->toString(), $company, MarketplaceType::OZON);
        $connection->setApiKey('secret-ozon-api-key-value');
        $connection->setClientId('ozon-client-id');
        $this->em()->persist($connection);
        $this->em()->flush();

        return $connection;
    }

    private function onlyConnection(Company $company): MarketplaceConnection
    {
        $this->em()->clear();
        $connections = $this->repository()->findByCompany($this->em()->find(Company::class, $company->getId()) ?? $company);
        self::assertCount(1, $connections);

        return $connections[0];
    }

    private function repository(): MarketplaceConnectionRepository
    {
        return static::getContainer()->get(MarketplaceConnectionRepository::class);
    }

    private function loginWithActiveCompany(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }
}
