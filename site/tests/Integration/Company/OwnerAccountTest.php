<?php

declare(strict_types=1);

namespace App\Tests\Integration\Company;

use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;

final class OwnerAccountTest extends WebTestCaseBase
{
    public function testTwoCompaniesShareOnlyTheirOwnersBusinessAccount(): void
    {
        self::bootKernel();
        $em = $this->em();
        foreach ([1, 2] as $i) {
            $owner = UserBuilder::aUser()->withIndex($i)->build();
            $em->persist($owner);
            foreach ([$i, $i + 2] as $n) {
                $em->persist(CompanyBuilder::aCompany()->withIndex($n)->withOwner($owner)->build());
            }
        }
        $em->flush();
        $db = $em->getConnection();
        self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM owner_account WHERE NOT outsourcer'));
        self::assertSame(4, $db->fetchOne('SELECT COUNT(*) FROM companies c JOIN owner_account a ON a.owner_id=c.account_id AND a.owner_id=c.user_id'));
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM account_member'));
    }
}
