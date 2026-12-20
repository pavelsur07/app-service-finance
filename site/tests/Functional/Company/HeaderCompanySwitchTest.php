<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Выбор компании в шапке строится из компаний, доступных пользователю (свои и те, где он
 * активный участник), и отмечает реально активную компанию. Переключение принимает те же
 * компании: список и проверка доступа — одна политика (`CompanyFacade::userHasAccess`).
 */
final class HeaderCompanySwitchTest extends WebTestCaseBase
{
    private const FINANCE_URL = '/finance/cash-transactions/';

    public function testMemberOnlyUserSeesActiveMemberCompany(): void
    {
        $client = static::createClient();
        // Приглашённый участник без своих компаний — роль как после регистрации по приглашению.
        $member = $this->user(1, 'ROLE_COMPANY_USER');
        $company = $this->company(2, 'Клиент Участника', $this->user(2));
        $this->membership($company, $member, 1);
        $this->em()->flush();

        $client->loginUser($member);
        $crawler = $client->request('GET', self::FINANCE_URL);
        self::assertResponseIsSuccessful();

        // Одна доступная компания — название текстом, без выпадающего списка.
        $switch = $this->switch($crawler);
        self::assertCount(0, $switch->filter('select'));
        self::assertSame('Клиент Участника', trim($switch->text()));
        self::assertSame($company->getId(), $client->getRequest()->getSession()->get('active_company_id'));
    }

    public function testOwnerAndMemberSeesGroupedListWithActiveMemberCompanySelected(): void
    {
        $client = static::createClient();
        $user = $this->user(3);
        $own = $this->company(3, 'А Своя компания', $user);
        $foreign = $this->company(4, 'Я Чужая компания', $this->user(4));
        $this->membership($foreign, $user, 2);
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $foreign->getId());
        $crawler = $client->request('GET', self::FINANCE_URL);
        self::assertResponseIsSuccessful();

        $select = $this->switch($crawler)->filter('select[name="company_id"][aria-label="Компания"][autocomplete="off"]');
        self::assertCount(1, $select);
        self::assertSame($foreign->getId(), $select->filter('option[selected]')->attr('value'));
        self::assertSame(['Мои компании', 'Участник'], $select->filter('optgroup')->each(static fn (Crawler $group): ?string => $group->attr('label')));
        self::assertSame($own->getId(), $select->filter('optgroup[label="Мои компании"] option')->attr('value'));
        self::assertSame($foreign->getId(), $select->filter('optgroup[label="Участник"] option')->attr('value'));
        // Группу варианта читает React-остров партнёра.
        self::assertSame(['own', 'member'], $select->filter('option')->each(static fn (Crawler $option): ?string => $option->attr('data-group')));
    }

    public function testMemberSwitchesToMemberCompany(): void
    {
        $client = static::createClient();
        $user = $this->user(5);
        $own = $this->company(5, 'Своя', $user);
        $foreign = $this->company(6, 'Где участник', $this->user(6));
        $this->membership($foreign, $user, 3);
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $own->getId());
        $crawler = $client->request('GET', self::FINANCE_URL);
        $form = $this->switch($crawler)->filter('form[action="/company/active"]')->form(['company_id' => $foreign->getId()]);
        $client->submit($form);

        self::assertResponseRedirects();
        self::assertSame($foreign->getId(), $client->getRequest()->getSession()->get('active_company_id'));

        // Нестрогая запись UUID принимается, в сессию попадает канонический вид: по нему сравнивают сайдбар и Actions.
        $token = (string) $form->getValues()['_token'];
        $client->request('POST', '/company/active', ['_token' => $token, 'company_id' => '{'.$own->getId().'}']);
        self::assertResponseRedirects();
        self::assertSame($own->getId(), $client->getRequest()->getSession()->get('active_company_id'));

        // Переключение из формы своей компании: на компанию участника — главная, а не обратно в форму
        // прежней компании по Referer; на свою — её форма.
        $referer = ['HTTP_REFERER' => 'http://localhost/company/'.$own->getId().'/edit'];
        $client->request('POST', '/company/active', ['_token' => $token, 'company_id' => $foreign->getId(), 'returnTo' => 'company_edit'], server: $referer);
        self::assertResponseRedirects('/');
        $client->request('POST', '/company/active', ['_token' => $token, 'company_id' => $own->getId(), 'returnTo' => 'company_edit'], server: $referer);
        self::assertResponseRedirects('/company/'.$own->getId().'/edit');
    }

    public function testSwitchToInaccessibleCompanyIsNotFound(): void
    {
        $client = static::createClient();
        $user = $this->user(7);
        $own = $this->company(7, 'Своя', $user);
        $stranger = $this->company(8, 'Чужая', $this->user(8));
        $revoked = $this->company(9, 'Бывшая', $this->user(9));
        $this->membership($revoked, $user, 4, CompanyMember::STATUS_DISABLED);
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $own->getId());

        $token = $this->csrfToken($client, 'company_set_active');
        foreach ([$stranger->getId(), $revoked->getId(), 'not-a-uuid'] as $companyId) {
            $client->request('POST', '/company/active', ['_token' => $token, 'company_id' => $companyId]);
            self::assertResponseStatusCodeSame(404, (string) $companyId);
            self::assertSame($own->getId(), $client->getRequest()->getSession()->get('active_company_id'));
        }
    }

    public function testSwitchWithoutValidTokenKeepsCompany(): void
    {
        $client = static::createClient();
        $user = $this->user(13);
        $own = $this->company(13, 'Первая', $user);
        $other = $this->company(14, 'Вторая', $user);
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $own->getId());

        foreach ([[], ['_token' => 'forged']] as $token) {
            $client->request('POST', '/company/active', $token + ['company_id' => $other->getId()], server: ['HTTP_REFERER' => 'http://localhost'.self::FINANCE_URL]);
            // Страница открывается заново уже со свежим токеном — повторное переключение сработает.
            self::assertResponseRedirects('http://localhost'.self::FINANCE_URL);
            self::assertSame($own->getId(), $client->getRequest()->getSession()->get('active_company_id'));
        }
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.toast-body', 'Компания не переключена');
        $client->submit($this->switch($crawler)->filter('form')->form(['company_id' => $other->getId()]));
        self::assertSame($other->getId(), $client->getRequest()->getSession()->get('active_company_id'));
    }

    public function testRevokedActiveCompanyIsReplacedWithNotice(): void
    {
        $client = static::createClient();
        $user = $this->user(10);
        $own = $this->company(10, 'Запасная', $user);
        $revoked = $this->company(11, 'Отозванная', $this->user(11));
        $this->membership($revoked, $user, 5, CompanyMember::STATUS_DISABLED);
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $revoked->getId());

        // Замену делает уже запрос с редиректом, а сказать о ней должна следующая страница.
        $client->request('GET', '/');
        self::assertResponseRedirects();
        self::assertSame($own->getId(), $client->getRequest()->getSession()->get('active_company_id'));
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();

        self::assertSame('Запасная', trim($this->switch($crawler)->text()));
        $notice = $crawler->filter('[data-test="company-replaced-notice"]');
        self::assertCount(1, $notice);
        self::assertStringContainsString('«Запасная»', $notice->text());

        // Уведомление — только в запросе, где компания была заменена.
        $crawler = $client->request('GET', self::FINANCE_URL);
        self::assertCount(0, $crawler->filter('[data-test="company-replaced-notice"]'));
    }

    public function testUserWithoutCompaniesSeesCreateLink(): void
    {
        $client = static::createClient();
        $user = $this->user(12);
        $this->em()->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/company/new');
        self::assertResponseIsSuccessful();

        $switch = $this->switch($crawler);
        self::assertCount(0, $switch->filter('select'));
        self::assertSame('Создать компанию', trim($switch->filter('a[href="/company/new"]')->text()));
    }

    private function switch(Crawler $crawler): Crawler
    {
        $switch = $crawler->filter('.page-wrapper > header.navbar .vf-company-switch');
        self::assertCount(1, $switch, 'В шапке нет выбора компании.');

        return $switch;
    }

    private function user(int $index, string $role = 'ROLE_COMPANY_OWNER'): User
    {
        $user = UserBuilder::aUser()
            ->withIndex(300 + $index)
            ->withEmail(sprintf('header-switch-%d@example.test', $index))
            ->withRoles([$role])
            ->build();
        $this->em()->persist($user);

        return $user;
    }

    private function company(int $index, string $name, User $owner): Company
    {
        $company = CompanyBuilder::aCompany()->withIndex(300 + $index)->withOwner($owner)->withName($name)->build();
        $owner->addCompany($company);
        $this->em()->persist($company);

        return $company;
    }

    private function membership(Company $company, User $user, int $index, string $status = CompanyMember::STATUS_ACTIVE): void
    {
        $role = new CompanyRole(sprintf('0190f2a4-0000-7000-8000-%012d', 300 + $index), 'Финансы '.$index, [Module::FINANCE->value => AccessLevel::READ->value], $company);
        $member = CompanyMemberBuilder::aMember()
            ->withId(sprintf('0190f2a4-0000-7000-9000-%012d', 300 + $index))
            ->withCompany($company)
            ->withUser($user)
            ->withRole(CompanyMember::ROLE_OPERATOR)
            ->withAccessRole($role)
            ->withStatus($status)
            ->build();
        $this->em()->persist($role);
        $this->em()->persist($member);
    }
}
