<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Company\Repository\FinancialResponsibilityCenterProjectRepository;
use App\Company\Repository\FinancialResponsibilityCenterRepository;
use App\Company\Repository\ProjectDirectionRepository;
use App\Shared\Service\RateLimiter\RegistrationRateLimiter;
use App\Tests\Support\Kernel\WebTestCaseBase;

final class PublicRegistrationFlowTest extends WebTestCaseBase
{
    public function testPublicRegistrationCreatesUserCompanyAndOwnerCompanyMember(): void
    {
        $client = static::createClient();
        $client->getContainer()->set(RegistrationRateLimiter::class, new RegistrationRateLimiter());
        $client->setServerParameter('REMOTE_ADDR', $this->uniqueClientIp());

        $email = 'owner-registration@example.test';
        $companyName = 'Registration LLC';
        $crawler = $client->request('GET', '/register');

        $form = $crawler->selectButton('Создать аккаунт')->form([
            'registration_form[companyName]' => $companyName,
            'registration_form[email]' => $email,
            'registration_form[plainPassword]' => 'password123',
            'registration_form[agreeTerms]' => 1,
            'registration_form[agreePersonalData]' => 1,
            'registration_form[website]' => '',
        ]);
        $client->submit($form);

        self::assertTrue($client->getResponse()->isRedirect());

        $em = $this->em();
        $userRepository = $em->getRepository(User::class);
        $registeredUser = $userRepository->findOneBy(['email' => $email]);

        self::assertSame(1, $userRepository->count([]));
        self::assertNotNull($registeredUser);

        $companyRepository = $em->getRepository(Company::class);
        $company = $companyRepository->findOneBy(['name' => $companyName]);

        self::assertSame(1, $companyRepository->count([]));
        self::assertNotNull($company);
        self::assertSame($registeredUser->getId(), $company->getUser()?->getId());

        $memberRepository = $em->getRepository(CompanyMember::class);
        $member = $memberRepository->findOneByCompanyAndUser($company, $registeredUser);

        self::assertSame(1, $memberRepository->count([]));
        self::assertNotNull($member);
        self::assertSame($company->getId(), $member->getCompany()->getId());
        self::assertSame($registeredUser->getId(), $member->getUser()->getId());
        self::assertSame(CompanyMember::ROLE_OWNER, $member->getRole());
        self::assertSame(CompanyMember::STATUS_ACTIVE, $member->getStatus());

        /** @var ProjectDirectionRepository $projectRepository */
        $projectRepository = $client->getContainer()->get(ProjectDirectionRepository::class);
        /** @var FinancialResponsibilityCenterRepository $centerRepository */
        $centerRepository = $client->getContainer()->get(FinancialResponsibilityCenterRepository::class);
        /** @var FinancialResponsibilityCenterProjectRepository $pairRepository */
        $pairRepository = $client->getContainer()->get(FinancialResponsibilityCenterProjectRepository::class);

        $project = $projectRepository->findDefaultForCompany($company);
        $center = $centerRepository->findGeneralByCompanyId((string) $company->getId());
        self::assertInstanceOf(ProjectDirection::class, $project);
        self::assertSame(ProjectDirection::CODE_GENERAL, $project->getSystemCode());
        self::assertInstanceOf(FinancialResponsibilityCenter::class, $center);
        self::assertTrue($pairRepository->isAllowed(
            (string) $company->getId(),
            (string) $project->getId(),
            $center->getId(),
        ));

        // Системные статьи ДДС создаёт Cash по CompanyCreatedEvent (этап 7.4 плана Cash).
        /** @var CashflowCategoryRepository $categoryRepository */
        $categoryRepository = $client->getContainer()->get(CashflowCategoryRepository::class);
        $systemCodes = array_values(array_filter(array_map(
            static fn (CashflowCategory $category): ?string => $category->getSystemCode(),
            $categoryRepository->findBy(['company' => $company]),
        )));
        sort($systemCodes);
        self::assertSame(['CF_FIN', 'CF_INV', 'CF_OP', 'CF_TECH', 'CF_TECH_IN', 'CF_TECH_OUT', 'CF_UNALLOC'], $systemCodes);
    }

    /**
     * Регрессия: кривой email маппился в User::setEmail() до валидации и ронял запрос в 500.
     */
    public function testInvalidEmailIsRejectedByFormInsteadOfCrashing(): void
    {
        $client = static::createClient();
        $client->getContainer()->set(RegistrationRateLimiter::class, new RegistrationRateLimiter());

        foreach (['not-an-email', 'ivan@company', ''] as $email) {
            $client->setServerParameter('REMOTE_ADDR', $this->uniqueClientIp());
            $crawler = $client->request('GET', '/register');

            $form = $crawler->selectButton('Создать аккаунт')->form([
                'registration_form[companyName]' => 'Invalid Email LLC',
                'registration_form[email]' => $email,
                'registration_form[plainPassword]' => 'password123',
                'registration_form[agreeTerms]' => 1,
                'registration_form[agreePersonalData]' => 1,
                'registration_form[website]' => '',
            ]);
            $crawler = $client->submit($form);

            self::assertSame(422, $client->getResponse()->getStatusCode(), sprintf('email "%s"', $email));
            // #<id>_error1 — блок ошибки, привязанный именно к полю email (bootstrap_5_layout),
            // а не статический invalid-feedback, который лежит в шаблоне всегда.
            $error = $crawler->filter('#registration_form_email_error1');
            self::assertSame('Введите корректный email', trim($error->text()), sprintf('email "%s"', $email));
        }

        self::assertSame(0, $this->em()->getRepository(User::class)->count([]));
    }

    /**
     * Регрессия: 14–15.01.2026 боты регистрировали чужие адреса со спамом и ссылкой
     * в названии компании, а письмо «Регистрация завершена» доставляло его жертве.
     */
    public function testCompanyNameWithLinkOrTooLongIsRejected(): void
    {
        $client = static::createClient();
        $client->getContainer()->set(RegistrationRateLimiter::class, new RegistrationRateLimiter());

        $names = [
            'link' => '🏆 Поздравляем! Заберите приз на https://example.invalid/prize',
            'domain' => 'Выигрыш ждёт вас на prize-win.online',
            'www' => 'Акция www.example',
            'long' => str_repeat('Очень длинное имя ', 8),
        ];
        foreach ($names as $case => $name) {
            $client->setServerParameter('REMOTE_ADDR', $this->uniqueClientIp());
            $crawler = $client->request('GET', '/register');

            $form = $crawler->selectButton('Создать аккаунт')->form([
                'registration_form[companyName]' => $name,
                'registration_form[email]' => sprintf('spam-%s@example.test', $case),
                'registration_form[plainPassword]' => 'password123',
                'registration_form[agreeTerms]' => 1,
                'registration_form[agreePersonalData]' => 1,
                'registration_form[website]' => '',
            ]);
            $crawler = $client->submit($form);

            self::assertSame(422, $client->getResponse()->getStatusCode(), $case);
            self::assertCount(1, $crawler->filter('#registration_form_companyName_error1'), $case);
        }

        self::assertSame(0, $this->em()->getRepository(User::class)->count([]));
    }

    /**
     * Клиентский гейт не должен быть строже серверного предиката: Assert::email() с
     * FILTER_FLAG_EMAIL_UNICODE принимает unicode в локальной части, а HTML5-валидация
     * type="email" — нет. BrowserKit HTML5 не исполняет, поэтому тип поля проверяем явно.
     */
    public function testUnicodeEmailIsAcceptedAndFieldIsNotHtml5Constrained(): void
    {
        $client = static::createClient();
        $client->getContainer()->set(RegistrationRateLimiter::class, new RegistrationRateLimiter());
        $client->setServerParameter('REMOTE_ADDR', $this->uniqueClientIp());

        $crawler = $client->request('GET', '/register');

        self::assertSame(
            'text',
            $crawler->filter('#registration_form_email')->attr('type'),
            'type="email" отрезал бы unicode-адреса, которые сервер принимает',
        );

        $form = $crawler->selectButton('Создать аккаунт')->form([
            'registration_form[companyName]' => 'Unicode Email LLC',
            'registration_form[email]' => 'иван@example.com',
            'registration_form[plainPassword]' => 'password123',
            'registration_form[agreeTerms]' => 1,
            'registration_form[agreePersonalData]' => 1,
            'registration_form[website]' => '',
        ]);
        $client->submit($form);

        self::assertTrue($client->getResponse()->isRedirect());
        self::assertNotNull($this->em()->getRepository(User::class)->findOneBy(['email' => 'иван@example.com']));
    }

    /**
     * Согласие на обработку ПДн — отдельное и обязательное (AUTH-SPEC §5): без него
     * аккаунт не создаётся, даже если условия приняты.
     */
    public function testRegistrationWithoutPersonalDataConsentIsRejected(): void
    {
        $client = static::createClient();
        $client->getContainer()->set(RegistrationRateLimiter::class, new RegistrationRateLimiter());
        $client->setServerParameter('REMOTE_ADDR', $this->uniqueClientIp());

        $crawler = $client->request('GET', '/register');
        $form = $crawler->selectButton('Создать аккаунт')->form([
            'registration_form[companyName]' => 'No Consent LLC',
            'registration_form[email]' => 'no-consent@example.test',
            'registration_form[plainPassword]' => 'password123',
            'registration_form[agreeTerms]' => 1,
            'registration_form[website]' => '',
        ]);
        $crawler = $client->submit($form);

        self::assertSame(422, $client->getResponse()->getStatusCode());
        self::assertSame(
            'Нужно согласие на обработку персональных данных',
            trim($crawler->filter('#registration_form_agreePersonalData_error1')->text()),
        );
        self::assertSame('true', $crawler->filter('#registration_form_agreePersonalData')->attr('aria-invalid'));
        self::assertSame(0, $this->em()->getRepository(User::class)->count([]));
    }

    public function testPasswordShorterThanTenCharactersIsRejected(): void
    {
        $client = static::createClient();
        $client->getContainer()->set(RegistrationRateLimiter::class, new RegistrationRateLimiter());
        $client->setServerParameter('REMOTE_ADDR', $this->uniqueClientIp());

        $crawler = $client->request('GET', '/register');
        $form = $crawler->selectButton('Создать аккаунт')->form([
            'registration_form[companyName]' => 'Short Password LLC',
            'registration_form[email]' => 'short-password@example.test',
            'registration_form[plainPassword]' => 'abcdefghi',
            'registration_form[agreeTerms]' => 1,
            'registration_form[agreePersonalData]' => 1,
            'registration_form[website]' => '',
        ]);
        $client->submit($form);

        self::assertSame(422, $client->getResponse()->getStatusCode());
        self::assertSame(0, $this->em()->getRepository(User::class)->count([]));
    }

    /**
     * Занятый email — плашка над формой со ссылкой на вход, а не ошибка у поля;
     * второй аккаунт не создаётся.
     */
    public function testTakenEmailShowsAlertAndCreatesNoSecondAccount(): void
    {
        $client = static::createClient();
        $client->getContainer()->set(RegistrationRateLimiter::class, new RegistrationRateLimiter());
        $fields = [
            'registration_form[companyName]' => 'Taken Email LLC',
            'registration_form[email]' => 'taken@example.test',
            'registration_form[plainPassword]' => 'password123',
            'registration_form[agreeTerms]' => 1,
            'registration_form[agreePersonalData]' => 1,
            'registration_form[website]' => '',
        ];

        $client->setServerParameter('REMOTE_ADDR', $this->uniqueClientIp());
        $client->submit($client->request('GET', '/register')->selectButton('Создать аккаунт')->form($fields));
        self::assertTrue($client->getResponse()->isRedirect());
        $crawler = $client->request('GET', '/company/');
        $client->submit($crawler->filter('#sidebar-menu .vf-sidebar-user form')->selectButton('Выйти')->form(), serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/login');

        $client->setServerParameter('REMOTE_ADDR', $this->uniqueClientIp());
        $crawler = $client->submit($client->request('GET', '/register')->selectButton('Создать аккаунт')->form($fields));

        self::assertSame(422, $client->getResponse()->getStatusCode());
        $alert = $crawler->filter('.vf-auth__alert');
        self::assertCount(1, $alert);
        self::assertStringContainsString('Этот email уже зарегистрирован', $alert->text());
        self::assertSame('/login', $alert->filter('a')->attr('href'));
        self::assertCount(0, $crawler->filter('#registration_form_email_error1'));
        self::assertSame('true', $crawler->filter('#registration_form_email')->attr('aria-invalid'));
        self::assertSame(1, $this->em()->getRepository(User::class)->count(['email' => 'taken@example.test']));
    }

    private function uniqueClientIp(): string
    {
        return sprintf(
            '2001:db8:%x:%x:%x:%x::1',
            random_int(0, 0xFFFF),
            random_int(0, 0xFFFF),
            random_int(0, 0xFFFF),
            random_int(0, 0xFFFF),
        );
    }
}
