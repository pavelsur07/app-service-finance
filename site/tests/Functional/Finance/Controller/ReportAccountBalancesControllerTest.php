<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance\Controller;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Accounts\MoneyAccountDailyBalance;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ReportAccountBalancesControllerTest extends WebTestCaseBase
{
    public function testIndex(): void
    {
        $client = static::createClient();
        $container = static::getContainer();
        $em = $container->get('doctrine.orm.entity_manager');
        $hasher = $container->get(UserPasswordHasherInterface::class);

        $user = new User(Uuid::uuid4()->toString());
        $user->setEmail('test@example.com');
        $user->setPassword($hasher->hashPassword($user, 'password'));
        $company = new Company(Uuid::uuid4()->toString(), $user);
        $company->setName('TestCo');
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'Main', 'RUB');
        $account->setOpeningBalance('0');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));
        $balance = new MoneyAccountDailyBalance(
            Uuid::uuid4()->toString(),
            $company,
            $account,
            new \DateTimeImmutable('today'),
            '0', '0', '0', '100', 'RUB'
        );

        $em->persist($user);
        $em->persist($company);
        $em->persist($account);
        $em->persist($balance);
        $em->flush();

        $client->loginUser($user);
        $client->request('GET', '/finance/reports/account-balances');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2.page-title', 'Остатки по счетам / кассам / кошелькам');

        $client->request('POST', '/finance/reports/account-balances/recalc', [
            '_token' => 'invalid',
        ]);
        self::assertResponseRedirects('/finance/reports/account-balances');

        $client->request('POST', '/finance/reports/account-balances/recalc', [
            '_token' => $this->csrfToken($client, 'recalc_balances'),
            'from' => '2024-01-01',
            'to' => '2024-01-05',
            'backDate' => '2024-01-05',
        ]);
        self::assertResponseRedirects('/finance/reports/account-balances?date=2024-01-05');
        $client->followRedirect();
        self::assertStringContainsString('Пересчёт выполнен: 01.01.2024 — 05.01.2024.', (string) $client->getResponse()->getContent());
    }
}
