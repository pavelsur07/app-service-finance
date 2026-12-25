<?php

declare(strict_types=1);

namespace App\Tests\Functional\Deals;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Deals\Entity\Deal;
use App\Deals\Enum\DealAdjustmentType;
use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealStatus;
use App\Deals\Enum\DealType;
use App\Deals\Service\DealManager;
use App\Deals\Service\Request\AddDealAdjustmentRequest;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Deals\DealBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Форма создания и карточка сделки показывают русские подписи, а не коды.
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
        self::assertSame(['Продажа', 'Услуга', 'Работы', 'Договор', 'Проект'], $this->options($crawler, 'create_deal[type]'));
        self::assertSame(['Магазин', 'Розница', 'Опт', 'Услуги', 'Другое'], $this->options($crawler, 'create_deal[channel]'));
    }

    public function testChosenLabelsAreSavedAsEnumValues(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9523);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $crawler = $client->request('GET', '/deals/new');
        $form = $crawler->selectButton('Создать')->form();
        $form['create_deal[recognizedAt]'] = '2026-12-25';
        foreach (['create_deal[type]' => 'Договор', 'create_deal[channel]' => 'Услуги'] as $field => $label) {
            $option = $crawler->filterXPath(sprintf('//select[@name="%s"]/option[normalize-space()="%s"]', $field, $label));
            $form[$field] = (string) $option->attr('value');
        }
        $client->submit($form);

        self::assertResponseRedirects();
        $this->em()->clear();
        $deal = $this->em()->getRepository(Deal::class)->findOneBy(['company' => $company->getId()]);
        self::assertNotNull($deal);
        self::assertSame(DealType::CONTRACT, $deal->getType());
        self::assertSame(DealChannel::SERVICES, $deal->getChannel());
    }

    public function testCardShowsRussianStatusChannelAndAdjustmentType(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9522);
        $deal = DealBuilder::aDeal()
            ->forCompany($company)
            ->withStatus(DealStatus::CONFIRMED)
            ->withChannel(DealChannel::WHOLESALE)
            ->withType(DealType::PROJECT)
            ->build();
        $this->em()->persist($deal);
        $this->em()->flush();
        static::getContainer()->get(DealManager::class)->addAdjustment(new AddDealAdjustmentRequest(
            recognizedAt: new \DateTimeImmutable('2024-02-02'),
            amount: '5.00',
            type: DealAdjustmentType::DISCOUNT,
        ), $deal, $owner, $company);
        $this->login($client, $owner, $company);

        $crawler = $client->request('GET', '/deals/'.$deal->getId());

        self::assertResponseIsSuccessful();
        self::assertSame('Проект', $this->cardValue($crawler, 'Тип сделки'));
        self::assertSame('Опт', $this->cardValue($crawler, 'Канал'));
        self::assertSame('Подтверждена', $this->cardValue($crawler, 'Статус'));
        self::assertSame('Скидка', trim($crawler->filter('#deal-tab-adjustments tbody td')->first()->text()));
        self::assertSame(['Товар', 'Услуга', 'Работа', 'Поездка'], $this->options($crawler, 'deal_item[kind]'));
        self::assertSame(['Возврат', 'Скидка', 'Исправление'], $this->options($crawler, 'deal_adjustment[type]'));
    }

    /** @return list<string> */
    private function options(Crawler $crawler, string $field): array
    {
        return $crawler->filter(sprintf('select[name="%s"] option', $field))->each(static fn (Crawler $option): string => trim($option->text()));
    }

    private function cardValue(Crawler $crawler, string $label): string
    {
        return trim($crawler->filterXPath(sprintf('//div[normalize-space()="%s"]/following-sibling::div[1]', $label))->text());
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
