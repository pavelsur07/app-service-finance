<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

final class PaymentCalendarForecastTest extends WebTestCaseBase
{
    public function testForeignCurrencyAccountShowsPlansAndExplainsUnavailableForecast(): void
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('calendar-fx@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($user)->build();
        $rub = new MoneyAccount(Uuid::uuid7()->toString(), $company, MoneyAccountType::BANK, 'Рублёвый счёт', 'RUB');
        $usd = new MoneyAccount(Uuid::uuid7()->toString(), $company, MoneyAccountType::BANK, 'Валютный счёт', 'USD');
        $day = new \DateTimeImmutable('today');
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $company);
        $category->setName('Валютная подписка');
        $usdPlan = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $day, '10.00');
        $usdPlan->setMoneyAccount($usd);
        $late = new PaymentPlan(Uuid::uuid7()->toString(), $company, $category, $day->modify('-1 day'), '12.50');
        $this->em()->persist($late);
        foreach ([$user, $company, $rub, $usd, $category, $usdPlan] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $url = '/finance/payment-calendar?from='.$day->format('Y-m-d').'&to='.$day->format('Y-m-d');
        $crawler = $client->request('GET', $url.'&account_id='.$usd->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Прогноз доступен только для рублёвых счетов.', $crawler->text());
        self::assertStringContainsString('Валютная подписка', $crawler->text());
        self::assertStringNotContainsString('Баланс остаётся неотрицательным', $crawler->text());
        self::assertSame('[]', $crawler->filter('[data-forecast-series]')->attr('data-forecast-series'));
        self::assertSame($usd->getId(), $crawler->filter('#filter-account option[selected]')->attr('value'));

        $crawler = $client->request('GET', $url.'&account_id='.$rub->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Прогноз в рублях', $crawler->text());
        self::assertStringNotContainsString('В прогноз вошли', $crawler->text());
        self::assertStringContainsString('Баланс остаётся неотрицательным', $crawler->text());

        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('В прогноз вошли просроченные платежи на 12,50', $crawler->text());
        self::assertStringNotContainsString('Просроченные поступления', $crawler->text());

        $crawler = $client->request('GET', $url.'&account_id='.Uuid::uuid7()->toString());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Счёт недоступен.', $crawler->text());
    }
}
