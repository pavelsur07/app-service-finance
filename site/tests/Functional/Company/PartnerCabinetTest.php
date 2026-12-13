<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;

final class PartnerCabinetTest extends WebTestCaseBase
{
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
        $browser->loginUser($owner);
        $browser->request('POST', '/partners/invite');
        self::assertResponseStatusCodeSame(403);
        $browser->request('GET', '/partners/cash/'.$company->getId().'/'.$owner->getId());
        self::assertResponseStatusCodeSame(403);
    }
}
