<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;

final class PartnerCabinetTest extends WebTestCaseBase
{
    use PartnerBrowser;

    public function testInboxAndProposalRequireVerifiedRecipientAndExplicitConsent(): void
    {
        $browser = self::createClient();
        $em = $this->em();
        foreach ([1, 2, 3] as $i) {
            $users[$i] = UserBuilder::aUser()->withIndex($i)->withId(\Ramsey\Uuid\Uuid::uuid7()->toString())->build();
            $em->persist($users[$i]);
            $companies[$i] = CompanyBuilder::aCompany()->withIndex($i)->withOwner($users[$i])->build();
            $em->persist($companies[$i]);
        }
        $em->flush();
        $db = $em->getConnection();
        $partner = (string) $users[1]->getId();
        $db->executeStatement('UPDATE owner_account SET outsourcer=true WHERE owner_id=?', [$partner]);
        $action = self::getContainer()->get(\App\Company\Application\PartnerAccessAction::class);
        $action->invite($partner, 'client', (string) $users[2]->getEmail());
        $browser->loginUser($users[2]);
        $data = $this->cabinet($browser);
        self::assertSame([], $data['inbox']);
        $proposal = ['email' => $users[1]->getEmail(), 'permissions' => [$companies[2]->getId() => 'read'], 'until' => '2099-12-20'];
        $browser->jsonRequest('POST', '/api/partners/propose', ['operation' => 'propose'] + $proposal, ['HTTP_X_CSRF_TOKEN' => $data['csrf']]);
        self::assertResponseStatusCodeSame(403);
        $this->unlock($browser);
        $invite = $this->cabinet($browser)['inbox'][0];
        self::assertSame($users[1]->getEmail(), $invite['email']);
        $this->command($browser, 'declineInbox', ['digest' => $invite['digest']]);
        self::assertTrue($this->command($browser, 'propose', $proposal)['sent']);
        $data = $this->cabinet($browser);
        self::assertNull($data['contract']);
        $id = $data['outgoing']['id'];
        $browser->getCookieJar()->clear();
        $browser->loginUser($users[1]);
        self::assertSame([], $this->cabinet($browser)['proposals']);
        $this->unlock($browser);
        $row = $this->cabinet($browser)['proposals'][0];
        self::assertSame($id, $row['id']);
        self::assertSame('2099-12-20', $row['until']);
        $this->command($browser, 'approve', ['id' => $id, 'permissions' => [$companies[2]->getId() => 'write']]);
        self::assertSame('read', $this->cabinet($browser)['clients'][0]['permission']);
        $this->command($browser, 'invite', ['kind' => 'client', 'email' => $users[3]->getEmail()]);
        $browser->getCookieJar()->clear();
        $browser->loginUser($users[3]);
        $this->unlock($browser);
        $invite = $this->cabinet($browser)['inbox'][0];
        $this->command($browser, 'acceptInbox', ['digest' => $invite['digest'], 'permissions' => [$companies[3]->getId() => 'write']]);
        self::assertSame('write', $this->cabinet($browser)['scopes'][0]['permission']);
        self::assertSame([], $this->cabinet($browser)['inbox']);
    }

    public function testOwnerApprovesCompanyAndCanRevokeExistingSession(): void
    {
        $browser = self::createClient();
        $em = $this->em();
        $partner = UserBuilder::aUser()->withIndex(1)->withId(\Ramsey\Uuid\Uuid::uuid7()->toString())->build();
        $owner = UserBuilder::aUser()->withIndex(2)->build();
        $own = CompanyBuilder::aCompany()->withIndex(1)->withOwner($partner)->withName('Своя')->build();
        $client = CompanyBuilder::aCompany()->withIndex(2)->withOwner($owner)->withName('Клиент')->build();
        $hidden = CompanyBuilder::aCompany()->withIndex(3)->withOwner($owner)->withName('Закрытая')->build();
        foreach ([$owner, $partner, $own, $client, $hidden] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $db = $em->getConnection();
        $db->executeStatement('UPDATE owner_account SET outsourcer=true WHERE owner_id=?', [$partner->getId()]);
        $browser->loginUser($partner);
        $browser->request('GET', '/partners?view=owner');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-island="partners"]');
        self::assertSelectorTextContains('aside', 'Аутсорсинг');
        self::assertSelectorNotExists('[data-island="partner-switcher"]');
        self::assertSelectorNotExists('form[action^="/partners/"]');
        $locked = $this->cabinet($browser);
        self::assertTrue($locked['locked']);
        self::assertEmpty($locked['clients']);
        $browser->jsonRequest('POST', '/api/partners/invite', ['operation' => 'invite'], ['HTTP_X_CSRF_TOKEN' => $locked['csrf']]);
        self::assertResponseStatusCodeSame(403);
        $this->unlock($browser);
        $token = $this->command($browser, 'invite', ['email' => $owner->getEmail(), 'kind' => 'client'])['token'];
        $browser->loginUser($owner);
        $preview = $this->command($browser, 'preview', ['token' => $token]);
        self::assertSame('client', $preview['kind']);
        self::assertSame(0, $db->fetchOne('SELECT count(*) FROM partner_contract'));
        $this->command($browser, 'accept', ['token' => $token, 'permissions' => [$client->getId() => 'read'], 'until' => '2099-12-20']);
        $contract = $this->cabinet($browser)['contract'];
        self::assertSame('2099-12-20', $contract['until']);
        $browser->getCookieJar()->clear();
        $browser->loginUser($partner);
        self::assertTrue($this->cabinet($browser)['locked']);
        $this->unlock($browser);
        $data = $this->cabinet($browser);
        self::assertStringNotContainsString('Закрытая', json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        $row = $data['clients'][0];
        self::assertSame('2099-12-20', $row['until']);
        $change = ['scope' => $row['id'], 'employee' => $partner->getId(), 'permission' => 'read', 'consent' => $row['consent_id'], 'version' => $row['version']];
        $browser->request('GET', '/partners');
        self::assertSelectorNotExists('[data-island="partner-switcher"]');
        $this->command($browser, 'assign', ['changes' => [$change]]);
        $page = $browser->request('GET', '/partners');
        $list = $page->filter('[data-island="partner-switcher"]')->attr('data-clients');
        self::assertNotNull($list);
        // Остров монтируется только поверх формы со списком своих компаний — она есть при любом их числе.
        self::assertCount(1, $page->filter('[data-island="partner-switcher"] form[action="/company/active"] select[name="company_id"]'));
        // Токен переключения читают остров шапки и «Мои компании» в портфеле.
        self::assertCount(1, $page->filter('[data-island="partner-switcher"] form input[name="_token"]'));
        self::assertNotEmpty($page->filter('[data-island="partners"]')->attr('data-switch-csrf'));
        self::assertSame([$client->getId()], array_column(json_decode($list, true, 512, \JSON_THROW_ON_ERROR), 'company'));
        $before = $browser->getRequest()->getSession()->get('active_company_id');
        $browser->jsonRequest('POST', '/api/partners/assign', ['operation' => 'assign', 'changes' => [$change]], ['HTTP_X_CSRF_TOKEN' => $data['csrf']]);
        self::assertResponseStatusCodeSame(409);
        $url = $this->command($browser, 'select', ['company' => $client->getId(), 'scope' => $row['id']])['url'];
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame($before, $browser->getRequest()->getSession()->get('active_company_id'));
        self::assertSelectorExists('[data-island="partner-cash"]');
        $browser->request('POST', '/api'.$url);
        self::assertResponseStatusCodeSame(403);
        self::getContainer()->get(\App\Company\Application\PartnerAccessAction::class)->revoke((string) $owner->getId(), 'revoke', $contract['consent_id']);
        $browser->request('GET', '/partners');
        self::assertSelectorNotExists('[data-island="partner-switcher"]');
        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(403);
    }

    public function testWrongTokenAndUnselectedCompanyFailClosed(): void
    {
        $browser = self::createClient();
        $owner = UserBuilder::aUser()->build();
        $em = $this->em();
        $em->persist($owner);
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $em->persist($company);
        $em->flush();
        $command = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::getContainer()->get('kernel')))->find('app:company:outsourcer'));
        self::assertSame(0, $command->execute(['owner' => $owner->getId(), 'mode' => 'enable']));
        self::assertTrue($em->getConnection()->fetchOne('SELECT outsourcer FROM owner_account WHERE owner_id=?', [$owner->getId()]));
        self::assertSame(1, $em->getConnection()->fetchOne("SELECT COUNT(*) FROM partner_history WHERE event='admin_enable'"));
        $browser->loginUser($owner);
        $browser->request('POST', '/partners/invite');
        self::assertResponseStatusCodeSame(403);
        $browser->request('POST', '/api/partners/invite');
        self::assertResponseStatusCodeSame(403);
        $browser->request('GET', '/partners/cash/'.$company->getId().'/'.$owner->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testAttemptsExpiryAndReplay(): void
    {
        $browser = self::createClient();
        $owner = UserBuilder::aUser()->withId(\Ramsey\Uuid\Uuid::uuid7()->toString())->build();
        $em = $this->em();
        $em->persist($owner);
        $em->persist(CompanyBuilder::aCompany()->withOwner($owner)->build());
        $em->flush();
        $db = $em->getConnection();
        $db->executeStatement('UPDATE owner_account SET outsourcer=true WHERE owner_id=?', [$owner->getId()]);
        $browser->loginUser($owner);
        $send = function () use ($browser): string {
            $this->command($browser, 'code');
            $mail = self::getMailerMessage();
            self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $mail);
            self::assertSame(1, preg_match('/[0-9]{6}/', (string) $mail->getHtmlBody(), $match));

            return $match[0];
        };
        $reject = function (string $code) use ($browser): void {
            $csrf = $this->cabinet($browser)['csrf'];
            $browser->jsonRequest('POST', '/api/partners/verify', ['operation' => 'verify', 'code' => $code], ['HTTP_X_CSRF_TOKEN' => $csrf]);
            self::assertResponseStatusCodeSame(403);
        };
        $first = $send();
        for ($i = 0; $i < 5; ++$i) {
            $reject('000000');
        }
        $reject($first);
        $db->executeStatement('UPDATE partner_challenge SET failures=10,attempts=5 WHERE user_id=?', [$owner->getId()]);
        $reject($first);
        $csrf = $this->cabinet($browser)['csrf'];
        $browser->jsonRequest('POST', '/api/partners/code', ['operation' => 'code'], ['HTTP_X_CSRF_TOKEN' => $csrf]);
        self::assertResponseStatusCodeSame(429);
        $db->executeStatement("UPDATE partner_challenge SET window_start=now()-interval '61 minutes' WHERE user_id=?", [$owner->getId()]);
        $second = $send();
        self::assertSame(0, $db->fetchOne('SELECT failures FROM partner_challenge WHERE user_id=?', [$owner->getId()]));
        $db->executeStatement('UPDATE partner_challenge SET expires_at=now() WHERE user_id=?', [$owner->getId()]);
        $reject($second);
        $third = $send();
        $browser->getCookieJar()->clear();
        $browser->loginUser($owner);
        $reject($third);
        $fourth = $send();
        $this->command($browser, 'verify', ['code' => $fourth]);
        self::assertFalse($this->cabinet($browser)['locked']);
        $reject($fourth);
        $csrf = $this->cabinet($browser)['csrf'];
        $browser->jsonRequest('POST', '/api/partners/code', ['operation' => 'code'], ['HTTP_X_CSRF_TOKEN' => $csrf]);
        self::assertResponseStatusCodeSame(429);
    }

    public function testSqlCountDoesNotGrowWithClientPage(): void
    {
        $browser = self::createClient();
        $em = $this->em();
        $partner = UserBuilder::aUser()->withId(\Ramsey\Uuid\Uuid::uuid7()->toString())->build();
        $em->persist($partner);
        $em->persist(CompanyBuilder::aCompany()->withOwner($partner)->build());
        $em->flush();
        $db = $em->getConnection();
        $id = (string) $partner->getId();
        $db->executeStatement('UPDATE owner_account SET outsourcer=true WHERE owner_id=?', [$id]);
        $browser->loginUser($partner);
        $this->unlock($browser);
        $em = $this->em();
        $db = $em->getConnection();
        $measure = function (string $search, int $count) use ($browser): int {
            $browser->enableProfiler();
            $browser->request('GET', '/api/partners?q='.$search);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertCount($count, $data['clients']);
            $profile = $browser->getProfile();
            self::assertInstanceOf(\Symfony\Component\HttpKernel\Profiler\Profile::class, $profile);
            $collector = $profile->getCollector('db');
            self::assertInstanceOf(\Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector::class, $collector);

            return $collector->getQueryCount();
        };
        $action = new \App\Company\Application\PartnerAccessAction($db, new \App\Company\Service\InviteTokenService());
        foreach (range(101, 150) as $index) {
            $owner = UserBuilder::aUser()->withIndex($index)->build();
            $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->withName('portfolio-'.$index)->build();
            $em->persist($owner);
            $em->persist($company);
            $em->flush();
            $action->accept($owner, $action->invite($id, 'client', (string) $owner->getEmail()), [(string) $company->getId() => 'read']);
        }
        self::assertSame($measure('portfolio-101', 1), $measure('portfolio-', 50));
    }
}
