<?php

declare(strict_types=1);

namespace App\Tests\Functional\Marketplace\Controller;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Страница «Подключения»: строка = кабинет, один статус, главное действие по состоянию. */
final class ConnectionsPageTest extends WebTestCaseBase
{
    public function testEmptyStateOffersToAddConnection(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Магазинов пока нет', $crawler->filter('.empty')->text());
        self::assertCount(1, $crawler->filter('.empty [data-bs-target="#modal-add-connection"]'));
        self::assertCount(0, $crawler->filter('[data-connections-maintenance]'));
    }

    public function testSellerAndAdsOfOzonAreOneCabinetUnderShopName(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $seller = $this->seedConnection($company, MarketplaceType::OZON, MarketplaceConnectionType::SELLER, 'Ozon — основной');
        $seller->markSyncSuccess();
        $this->seedConnection($company, MarketplaceType::OZON, MarketplaceConnectionType::PERFORMANCE);
        $this->em()->flush();
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');

        self::assertResponseIsSuccessful();
        $cabinets = $crawler->filter('[data-cabinet]');
        self::assertCount(1, $cabinets);
        self::assertSame('Ozon — основной', trim($cabinets->filter('[data-cabinet-title]')->text()));
        self::assertCount(2, $cabinets->filter('[data-connection-row]'));
        self::assertStringNotContainsString('Подключить рекламу', $cabinets->text());
        // Главное действие работающего Seller — синхронизация, и она одна.
        self::assertCount(1, $crawler->filter('[data-connection-sync]'));
        self::assertSame('Работает', trim($crawler->filter('[data-connection-badge]')->first()->text()));
    }

    public function testOzonWithoutAdsOffersToConnectThem(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $this->seedConnection($company, MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');

        $preset = $crawler->filter('[data-preset-type="performance"]');
        self::assertCount(1, $preset);
        self::assertSame('ozon', $preset->attr('data-preset-marketplace'));
    }

    public function testDisabledConnectionOffersToEnableAndNoSync(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $connection = $this->seedConnection($company, MarketplaceType::WILDBERRIES, MarketplaceConnectionType::SELLER);
        $connection->markSyncSuccess();
        $connection->setIsActive(false);
        $this->em()->flush();
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');

        $row = $crawler->filter('[data-connection-row]');
        self::assertSame('Выключено', trim($row->filter('[data-connection-badge]')->text()));
        self::assertCount(1, $row->filter(sprintf('form[action="/marketplace/connection/%s/toggle"] button', $connection->getId())));
        self::assertCount(0, $crawler->filter('[data-connection-sync]'));
        // Включить можно сразу, выключить нечего — пункта «Выключить» в меню нет.
        self::assertCount(0, $row->filter('[data-confirm-submit="Выключить"]'));
    }

    /** Выключение и удаление идут через подтверждение, и оно называет кабинет. */
    public function testDangerousActionsAskConfirmationNamingCabinet(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $connection = $this->seedConnection($company, MarketplaceType::WILDBERRIES, MarketplaceConnectionType::SELLER, 'WB Казань');
        $connection->markSyncSuccess();
        $this->em()->flush();
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');

        $delete = $crawler->filter(sprintf('[data-confirm-action="/marketplace/connection/%s/delete"]', $connection->getId()));
        self::assertCount(1, $delete);
        self::assertSame('danger', $delete->attr('data-confirm-variant'));
        self::assertStringContainsString('«WB Казань»', (string) $delete->attr('data-confirm-body'));
        self::assertNotSame('', (string) $delete->attr('data-confirm-token'));

        $disable = $crawler->filter(sprintf('[data-confirm-action="/marketplace/connection/%s/toggle"]', $connection->getId()));
        self::assertCount(1, $disable);
        self::assertStringContainsString('«WB Казань»', (string) $disable->attr('data-confirm-body'));
        self::assertCount(1, $crawler->filter('#modal-connection-confirm[data-confirm-modal]'));
    }

    public function testFailedConnectionKeepsRawErrorUnderDetails(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $connection = $this->seedConnection($company, MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $connection->setIsActive(false);
        $connection->setLastSyncError('Client-Id <b>не</b> найден');
        $this->em()->flush();
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');

        self::assertSame('Ошибка подключения', trim($crawler->filter('[data-connection-badge]')->text()));
        self::assertStringContainsString('Client-Id <b>не</b> найден', $crawler->filter('[data-connection-status] details')->text());
        self::assertCount(0, $crawler->filter('[data-connection-status] details b'), 'Текст ошибки маркетплейса экранируется');
    }

    /** Подключение, выключенное ошибкой, чинит новый ключ: он главное действие, «Включить» — запасное. */
    public function testFailedSellerOffersKeyUpdateFirst(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $seller = $this->seedConnection($company, MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $ads = $this->seedConnection($company, MarketplaceType::OZON, MarketplaceConnectionType::PERFORMANCE);
        foreach ([$seller, $ads] as $connection) {
            $connection->setIsActive(false);
            $connection->setLastSyncError('Client-Id не найден');
        }
        $this->em()->flush();
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');

        $sellerRow = $crawler->filter(sprintf('[data-connection-row="%s"]', $seller->getId()));
        $primary = $sellerRow->filter('a.btn-primary');
        self::assertCount(1, $primary);
        self::assertSame('Обновить ключ', trim($primary->text()));
        self::assertSame(sprintf('/marketplace/connection/%s/edit', $seller->getId()), $primary->attr('href'));
        self::assertCount(1, $sellerRow->filter(sprintf('form[action="/marketplace/connection/%s/toggle"] button.btn-outline-primary', $seller->getId())));

        // У рекламы ключ на странице настроек не обновляется — остаётся «Включить».
        $adsRow = $crawler->filter(sprintf('[data-connection-row="%s"]', $ads->getId()));
        self::assertStringNotContainsString('Обновить ключ', $adsRow->text());
        self::assertCount(1, $adsRow->filter(sprintf('form[action="/marketplace/connection/%s/toggle"] button', $ads->getId())));
    }

    public function testInitialLoadIsPolledAndPeriodSyncHasItsOwnUrl(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $connection = $this->seedConnection($company, MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');

        self::assertSame('Первичная загрузка', trim($crawler->filter('[data-connection-badge]')->text()));
        $status = $crawler->filter('[data-status-url]');
        self::assertSame(sprintf('/marketplace/connection/%s/status', $connection->getId()), $status->attr('data-status-url'));
        self::assertSame(
            sprintf('/marketplace/connection/%s/sync-period', $connection->getId()),
            $crawler->filter('[data-bs-target="#modal-sync-period"]')->attr('data-action'),
        );
    }

    /**
     * Опрос получает состояние из того же enum, что рисует страница: временная ошибка
     * включённого подключения — не «Ошибка подключения», а по-прежнему ACTIVE.
     */
    public function testStatusEndpointReportsServerState(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $connection = $this->seedConnection($company, MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $this->login($client, $user, $company);
        $url = sprintf('/marketplace/connection/%s/status', $connection->getId());

        $client->request('GET', $url);
        $loading = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('loading', $loading['state'] ?? null);

        $connection->markSyncSuccess();
        $connection->markSyncFailed('timeout');
        $this->em()->flush();
        $client->request('GET', $url);
        $afterError = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('active', $afterError['state'] ?? null);
        self::assertSame('error', $afterError['status'] ?? null);
    }

    public function testStatusEndpointHidesForeignConnection(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $otherOwner = UserBuilder::aUser()->withIndex(2)->withEmail('connections-page-other@test.local')->build();
        $otherCompany = CompanyBuilder::aCompany()->withIndex(2)->withOwner($otherOwner)->build();
        $this->em()->persist($otherOwner);
        $this->em()->persist($otherCompany);
        $foreign = $this->seedConnection($otherCompany, MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $this->login($client, $user, $company);

        $client->request('GET', sprintf('/marketplace/connection/%s/status', $foreign->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    /** Ни куска API-ключа в разметке: раньше выводились первые 4 символа. */
    public function testPageLeaksNoKeyMaterial(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->seedUserAndCompany();
        $this->seedConnection($company, MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');

        self::assertStringNotContainsString('qwer', $crawler->filter('[data-marketplace-connections]')->html());
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function seedUserAndCompany(): array
    {
        $user = UserBuilder::aUser()->withEmail('connections-page@test.local')->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();

        return [$user, $company];
    }

    private function seedConnection(Company $company, MarketplaceType $marketplace, MarketplaceConnectionType $type, ?string $name = null): MarketplaceConnection
    {
        $connection = new MarketplaceConnection(Uuid::uuid4()->toString(), $company, $marketplace, $type);
        $connection->setApiKey('qwerty-secret-api-key');
        if (MarketplaceType::OZON === $marketplace) {
            $connection->setClientId(MarketplaceConnectionType::SELLER === $type ? '123456' : 'abc@advertising.performance.ozon.ru');
        }
        $connection->rename($name);
        $this->em()->persist($connection);
        $this->em()->flush();

        return $connection;
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }
}
