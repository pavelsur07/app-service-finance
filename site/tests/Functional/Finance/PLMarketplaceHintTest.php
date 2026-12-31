<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Company\Enum\BusinessProfile;
use App\Finance\Application\Action\EnsureDefaultPLTreeAction;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Подсказка о статьях маркетплейса на странице подключений. */
final class PLMarketplaceHintTest extends WebTestCaseBase
{
    public function testConnectionsPageHintsUniversalCompanyWithoutMarketplaceLines(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->company(BusinessProfile::UNIVERSAL);
        $connection = new MarketplaceConnection(Uuid::uuid7()->toString(), $company, MarketplaceType::OZON);
        $connection->setApiKey('test-key');
        $this->em()->persist($connection);
        $this->em()->flush();
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-pl-extension-hint] a[href="/pl-categories/import?source=marketplace"]'));

        $client->jsonRequest('POST', '/api/finance/pl-categories/import/marketplace', [], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'finance_documents_api')]);
        self::assertResponseIsSuccessful();
        $crawler = $client->request('GET', '/marketplace/connections');
        self::assertCount(0, $crawler->filter('[data-pl-extension-hint]'));
    }

    public function testConnectionsPageHasNoHintForMarketplaceCompany(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->company(BusinessProfile::MARKETPLACE);
        $connection = new MarketplaceConnection(Uuid::uuid7()->toString(), $company, MarketplaceType::OZON);
        $connection->setApiKey('test-key');
        $this->em()->persist($connection);
        $this->em()->flush();
        $this->login($client, $user, $company);

        $crawler = $client->request('GET', '/marketplace/connections');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-pl-extension-hint]'));
    }

    /**
     * @return array{User, Company}
     */
    private function company(BusinessProfile $profile): array
    {
        $user = UserBuilder::aUser()->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $company->setBusinessProfile($profile);
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        (static::getContainer()->get(EnsureDefaultPLTreeAction::class))((string) $company->getId());

        return [$user, $company];
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $this->em()->clear();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }
}
