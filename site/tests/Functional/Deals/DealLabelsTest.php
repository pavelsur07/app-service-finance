<?php

declare(strict_types=1);

namespace App\Tests\Functional\Deals;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Deals\Entity\Deal;
use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Deals\ChargeTypeBuilder;
use App\Tests\Builders\Deals\DealBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Форма создания и карточка сделки получают русские подписи, а не коды.
 */
final class DealLabelsTest extends WebTestCaseBase
{
    public function testCreateFormListsRussianTypesAndChannels(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9521);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $crawler = $client->request('GET', '/deals/new');

        self::assertResponseIsSuccessful();
        self::assertSame(['Продажа', 'Услуга', 'Работы', 'Договор', 'Проект'], $this->options($crawler, 'types'));
        self::assertSame(['Магазин', 'Розница', 'Опт', 'Услуги', 'Другое'], $this->options($crawler, 'channels'));
    }

    public function testChosenLabelsAreSavedAsEnumValues(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9523);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->jsonRequest('POST', '/api/deals', ['requestId' => \Ramsey\Uuid\Uuid::uuid7()->toString(), 'type' => 'contract', 'channel' => 'services', 'recognizedAt' => '2026-12-25'], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'deals_api')]);
        self::assertResponseIsSuccessful();
        $deal = $this->em()->getRepository(Deal::class)->findOneBy(['company' => $company->getId()]);
        self::assertNotNull($deal);
        self::assertSame(DealType::CONTRACT, $deal->getType());
        self::assertSame(DealChannel::SERVICES, $deal->getChannel());
    }

    public function testCardShellCarriesRussianLabels(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9522);
        $deal = DealBuilder::aDeal()->forCompany($company)->build();
        $active = ChargeTypeBuilder::aChargeType()->forCompany($company)->build();
        $this->em()->persist($deal);
        $this->em()->persist($active);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $island = $client->request('GET', '/deals/'.$deal->getId())->filter('[data-island="deal-card"]');

        self::assertResponseIsSuccessful();
        $props = json_decode((string) $island->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([$deal->getId(), true], [$props['dealId'], $props['canWrite']]);
        self::assertSame(['Черновик', 'Подтверждена', 'Отменена'], array_column($props['statuses'], 'label'));
        self::assertSame(['Продажа', 'Услуга', 'Работы', 'Договор', 'Проект'], array_column($props['types'], 'label'));
        self::assertSame(['Магазин', 'Розница', 'Опт', 'Услуги', 'Другое'], array_column($props['channels'], 'label'));
        self::assertSame(['Товар', 'Услуга', 'Работа', 'Поездка'], array_column($props['itemKinds'], 'label'));
        self::assertSame(['Возврат', 'Скидка', 'Исправление'], array_column($props['adjustmentTypes'], 'label'));
        self::assertSame([['id' => $active->getId(), 'label' => $active->getName()]], $props['chargeTypes']);
    }

    /** @return list<string> */
    private function options(Crawler $crawler, string $field): array
    {
        $props = json_decode((string) $crawler->filter('[data-island="deal-form"]')->attr('data-props'), true);

        return array_column($props[$field], 'label');
    }

    /** @return array{0: User, 1: Company} */
    private function seedCompany(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);

        return [$owner, $company];
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }
}
