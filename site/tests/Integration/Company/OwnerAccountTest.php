<?php

declare(strict_types=1);

namespace App\Tests\Integration\Company;

use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class OwnerAccountTest extends WebTestCaseBase
{
    public function testDryRunResumeAndRetry(): void
    {
        $kernel = self::bootKernel();
        $em = $this->em();
        $owner = UserBuilder::aUser()->build();
        $em->persist($owner);
        foreach ([1, 2, 3] as $i) {
            $em->persist(CompanyBuilder::aCompany()->withIndex($i)->withOwner($owner)->build());
        }
        $em->flush();
        $db = $em->getConnection();
        $db->executeStatement('UPDATE companies SET account_id=NULL');
        $db->executeStatement('DELETE FROM owner_account');
        $command = new CommandTester((new Application($kernel))->find('app:company:link-accounts'));
        self::assertSame(0, $command->execute([]));
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM owner_account'));
        self::assertSame(2, $command->execute(['--execute' => true, '--expected-count' => '4']));
        $db->executeStatement('INSERT INTO owner_account(owner_id,outsourcer) SELECT DISTINCT user_id,TRUE FROM companies');
        $db->executeStatement('UPDATE companies SET account_id=user_id WHERE id=(SELECT id FROM companies LIMIT 1)');
        foreach ([2, 0] as $remaining) {
            self::assertSame(0, $command->execute(['--execute' => true, '--expected-count' => (string) $remaining]));
            self::assertSame(3, $db->fetchOne('SELECT COUNT(*) FROM companies WHERE account_id=user_id'));
            self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM owner_account WHERE outsourcer'));
        }
    }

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
