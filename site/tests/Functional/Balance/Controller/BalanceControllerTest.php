<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class BalanceControllerTest extends WebTestCaseBase
{
    public function testIndex(): void
    {
        $client = static::createClient();
        $container = static::getContainer();
        $em = $container->get('doctrine.orm.entity_manager');
        $hasher = $container->get(UserPasswordHasherInterface::class);

        $user = new User(Uuid::uuid4()->toString());
        $user->setEmail('balance-report@example.com');
        $user->setPassword($hasher->hashPassword($user, 'password'));
        $company = new Company(Uuid::uuid4()->toString(), $user);
        $company->setName('BalanceReportCo');

        $em->persist($user);
        $em->persist($company);
        $em->flush();

        $client->loginUser($user);
        $client->request('GET', '/balance/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-balance-root] h1.page-title', 'Баланс');
        self::assertSelectorTextSame('[data-balance-root] .vf-page-head__lead', 'Состояние на конец выбранной даты');
        self::assertSelectorNotExists('nav[aria-label="Путь"] a');
        self::assertSelectorExists('form.vf-card > .card-header > [data-balance-nav]');
        // Ленивый сид: компания без структуры получает её при первом открытии раздела.
        self::assertSame(34, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_articles WHERE company_id = ?', [$company->getId()]));
    }
}
