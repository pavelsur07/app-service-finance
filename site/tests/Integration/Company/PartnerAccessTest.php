<?php

declare(strict_types=1);

namespace App\Tests\Integration\Company;

use App\Company\Application\PartnerAccessAction;
use App\Company\Facade\PartnerAccessFacade;
use App\Company\Security\AccessLevel;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class PartnerAccessTest extends WebTestCaseBase
{
    public function testDelegationIsExplicitAndRevocable(): void
    {
        self::bootKernel();
        $em = $this->em();
        foreach ([1, 2, 3, 4] as $i) {
            $users[$i] = UserBuilder::aUser()->withIndex($i)->build();
            $em->persist($users[$i]);
            $companies[$i] = CompanyBuilder::aCompany()->withIndex($i)->withOwner($users[$i])->build();
            $em->persist($companies[$i]);
        }
        $em->flush();
        $db = $em->getConnection();
        $partner = (string) $users[1]->getId();
        $company = (string) $companies[2]->getId();
        $employee = (string) $users[3]->getId();
        $action = new PartnerAccessAction($db, new \App\Company\Service\InviteTokenService());
        $access = new PartnerAccessFacade($db, true);
        $this->denied(fn () => $action->invite($partner, 'client', 'client@example.test'));
        $db->executeStatement('UPDATE owner_account SET outsourcer=true WHERE owner_id=?', [$partner]);
        $token = $action->invite($partner, 'client', (string) $users[2]->getEmail());
        $this->denied(fn () => $action->accept($users[4], $token, [$company => 'write']));
        $this->denied(fn () => $action->accept($users[2], $token, [(string) $companies[4]->getId() => 'write']));
        $action->accept($users[2], $token, [$company => 'read']);
        $this->denied(fn () => $action->accept($users[2], $token, [$company => 'write']));
        $db->executeStatement('UPDATE owner_account SET outsourcer=true WHERE owner_id=?', [$users[4]->getId()]);
        $second = $action->invite((string) $users[4]->getId(), 'client', (string) $users[2]->getEmail());
        $this->denied(fn () => $action->accept($users[2], $second, [$company => 'read']));
        $grant = $db->fetchOne('SELECT id FROM partner_scope');
        $this->denied(fn () => $action->assign($partner, $grant, $employee, 'read'));
        $action->accept($users[3], $action->invite($partner, 'team', (string) $users[3]->getEmail()), []);
        $this->denied(fn () => $action->assign($partner, $grant, $employee, 'write'));
        $action->assign($partner, $grant, $employee, 'read');
        self::assertSame(AccessLevel::READ, $access->level($employee, $company, $grant));
        self::assertSame(AccessLevel::NONE, $access->level($partner, $company, $grant));
        self::assertSame(AccessLevel::NONE, $access->level($employee, (string) $companies[4]->getId(), $grant));
        self::assertSame(AccessLevel::NONE, (new PartnerAccessFacade($db, false))->level($employee, $company, $grant));
        $action->dismiss($partner, $employee);
        self::assertSame(AccessLevel::NONE, $access->level($employee, $company, $grant));
        $action->assign($partner, $grant, $partner, 'read');
        $client = (string) $users[2]->getId();
        $consent = $db->fetchOne('SELECT consent_id FROM partner_contract');
        $action->revoke($client, 'pause', $consent);
        self::assertSame(AccessLevel::NONE, $access->level($partner, $company, $grant));
        $action->revoke($client, 'resume', $consent);
        self::assertSame(AccessLevel::READ, $access->level($partner, $company, $grant));
        $db->executeStatement("UPDATE partner_contract SET expires_at=now()-INTERVAL '1 day'");
        self::assertSame(AccessLevel::NONE, $access->level($partner, $company, $grant));
        $db->executeStatement('UPDATE partner_contract SET expires_at=NULL');
        $action->revoke($client, 'revoke', $consent);
        $action->accept($users[2], $second, [$company => 'write']);
        $this->denied(fn () => $action->revoke($client, 'revoke', $consent));
        $next = $db->fetchOne('SELECT id FROM partner_scope');
        $newPartner = (string) $users[4]->getId();
        $action->assign($newPartner, $next, $newPartner, 'write');
        $action->restrict($client, $next, 'read');
        self::assertSame(AccessLevel::READ, $access->level($newPartner, $company, $next));
        $db->executeStatement("UPDATE partner_contract SET expires_at=now()-INTERVAL '1 day'");
        $action->accept($users[2], $action->invite($partner, 'client', (string) $users[2]->getEmail()), [$company => 'read']);
        self::assertSame(1, $db->fetchOne("SELECT COUNT(*) FROM partner_history WHERE event='expire'"));
        $next = $db->fetchOne('SELECT id FROM partner_scope');
        $action->restrict($client, $next, 'none');
        self::assertSame(AccessLevel::NONE, $access->level($newPartner, $company, $next));
        self::assertSame(AccessLevel::NONE, $access->level($partner, $company, $grant));
    }

    private function denied(callable $fn): void
    {
        try {
            $fn();
            self::fail('Доступ должен быть закрыт');
        } catch (AccessDeniedException) {
            self::addToAssertionCount(1);
        }
    }
}
