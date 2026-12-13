<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;

final class PartnerCabinetTest extends WebTestCaseBase
{
    public function testOwnerApprovesCompanyAndCanRevokeExistingSession(): void
    {
        $browser = self::createClient();
        $em = $this->em();
        $partner = UserBuilder::aUser()->withIndex(1)->build();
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
        $browser->request('GET', '/partners');
        self::assertResponseIsSuccessful();
        $browser->submitForm('Создать приглашение', ['email' => $owner->getEmail(), 'kind' => 'client']);
        $token = $browser->followRedirect()->filter('#invite-code')->text();
        $browser->loginUser($owner);
        $browser->request('GET', '/partners');
        $browser->submitForm('Проверить код', ['token' => $token]);
        $browser->followRedirect();
        $browser->submitForm('Подтвердить доступ', ['permissions['.$client->getId().']' => 'read', 'until' => '2099-12-20']);
        self::assertResponseRedirects('/partners');
        self::assertStringContainsString('по 20.12.2099 включительно', $browser->followRedirect()->text());
        $browser->loginUser($partner);
        $page = $browser->request('GET', '/partners');
        self::assertStringNotContainsString('Закрытая', $page->text());
        $browser->submitForm('Назначить', ['employee' => $partner->getId(), 'permission' => 'read']);
        $browser->followRedirect();
        $browser->submitForm('Открыть ДДС');
        $url = $browser->getResponse()->headers->get('Location');
        self::assertNotNull($url);
        $page = $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Только чтение', $page->text());
        $browser->request('POST', $url);
        self::assertResponseStatusCodeSame(403);
        self::getContainer()->get(\App\Company\Application\PartnerAccessAction::class)->revoke((string) $owner->getId(), 'revoke', $db->fetchOne('SELECT consent_id FROM partner_contract'));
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
        $browser->request('GET', '/partners/cash/'.$company->getId().'/'.$owner->getId());
        self::assertResponseStatusCodeSame(403);
    }
}
