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
    public function testProposalIsNotAccessAndRequiresTheSamePartiesAndCompanies(): void
    {
        self::bootKernel();
        $em = $this->em();
        foreach ([1, 2, 3] as $i) {
            $users[$i] = UserBuilder::aUser()->withIndex($i)->build();
            $em->persist($users[$i]);
            $companies[$i] = CompanyBuilder::aCompany()->withIndex($i)->withOwner($users[$i])->build();
            $em->persist($companies[$i]);
        }
        $em->flush();
        $db = $em->getConnection();
        $action = self::getContainer()->get(PartnerAccessAction::class);
        $partner = (string) $users[1]->getId();
        $email = (string) $users[1]->getEmail();
        $client = (string) $users[2]->getId();
        $company = (string) $companies[2]->getId();
        $rights = [$company => 'read'];
        $this->denied(fn () => $action->propose($client, $email, $rights, null));
        $db->executeStatement('UPDATE owner_account SET outsourcer=true WHERE owner_id<>?', [$client]);
        $this->denied(fn () => $action->propose($client, $email, [(string) $companies[3]->getId() => 'write'], null));
        $this->denied(fn () => $action->propose($client, $email, $rights, new \DateTimeImmutable('yesterday')));
        $action->propose($client, strtoupper($email), $rights, null);
        $id = $db->fetchOne('SELECT id FROM partner_proposal');
        self::assertSame(0, $db->fetchOne('SELECT count(*) FROM partner_contract'));
        $this->denied(fn () => $action->decide((string) $users[3]->getId(), $id, 'approve'));
        $this->denied(fn () => $action->decide($client, $id, 'approve'));
        $db->executeStatement('UPDATE companies SET account_id=NULL WHERE id=?', [$company]);
        $this->denied(fn () => $action->decide($partner, $id, 'approve'));
        $db->executeStatement('UPDATE companies SET account_id=user_id WHERE id=?', [$company]);
        $action->decide($client, $id, 'withdraw');
        $this->denied(fn () => $action->decide($partner, $id, 'approve'));
        $action->propose($client, $email, $rights, null);
        $id = $db->fetchOne('SELECT id FROM partner_proposal');
        $action->decide($partner, $id, 'reject');
        self::assertSame(0, $db->fetchOne('SELECT count(*) FROM partner_contract'));
        $action->propose($client, $email, $rights, null);
        $id = $db->fetchOne('SELECT id FROM partner_proposal');
        $action->decide($partner, $id, 'approve');
        self::assertSame('read', $db->fetchOne('SELECT permission FROM partner_scope'));
        $this->denied(fn () => $action->decide($partner, $id, 'approve'));
        $this->denied(fn () => $action->propose($client, $email, $rights, null));
    }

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
        $declined = $action->invite($partner, 'client', (string) $users[2]->getEmail());
        $this->denied(fn () => $action->decline($users[4], $declined));
        $action->decline($users[2], $declined);
        $this->denied(fn () => $action->accept($users[2], $declined, [$company => 'read']));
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

    public function testPortfolioIsolationAndAtomicChanges(): void
    {
        self::bootKernel();
        $em = $this->em();
        foreach (range(1, 5) as $i) {
            $people[$i] = UserBuilder::aUser()->withIndex($i)->build();
            $em->persist($people[$i]);
            $ids[$i] = (string) $people[$i]->getId();
        }
        foreach ([1 => 1, 1, 2, 2, 2, 3, 3] as $i => $owner) {
            $company = CompanyBuilder::aCompany()->withIndex($i)->withOwner($people[$owner])->withName('Фирма '.$i)->build();
            $em->persist($company);
            $companies[$i] = (string) $company->getId();
        }
        $em->flush();
        $db = $em->getConnection();
        $db->executeStatement('UPDATE owner_account SET outsourcer=true WHERE owner_id=?', [$ids[1]]);
        $action = new PartnerAccessAction($db, new \App\Company\Service\InviteTokenService());
        $query = new \App\Company\Application\Query\PartnerCabinetQuery($db);
        foreach ([2, 3, 4, 5] as $i) {
            $token = $action->invite($ids[1], $i < 4 ? 'client' : 'team', (string) $people[$i]->getEmail());
            $action->accept($people[$i], $token, match ($i) {
                2 => [$companies[3] => 'write', $companies[4] => 'read'],3 => [$companies[6] => 'write', $companies[7] => 'read'],default => [],
            });
        }
        $changes = [];
        foreach ($query($ids[1], true)['clients'] as $row) {
            if ($row['company_id'] === $companies[7]) {
                continue;
            }
            $changes[] = ['scope' => $row['id'], 'consent' => $row['consent_id'], 'version' => $row['version'], 'employee' => $ids[$row['client_id'] === $ids[2] ? 4 : 5], 'permission' => $row['permission']];
        }
        self::assertCount(3, $changes);
        $this->denied(fn () => $action->batch($ids[1], [$changes[0], ['employee' => $ids[2]] + $changes[1]]));
        self::assertSame(0, $db->fetchOne('SELECT count(*) FROM partner_assignment'));
        $action->batch($ids[1], $changes);
        self::assertSame(['Фирма 3', 'Фирма 4'], array_column($query($ids[4], true)['clients'], 'name'));
        self::assertSame(['Фирма 6'], array_column($query($ids[5], true)['clients'], 'name'));
        self::assertCount(3, $query($ids[2], false)['companies']);
        self::assertSame([], $query($ids[4], true, 'Фирма 7')['clients']);
        $contract = $query($ids[2], false)['contract'];
        $action->change($ids[2], 'update', ['consent' => $contract['consent_id'], 'version' => $contract['version']], [$companies[3] => 'read'], null);
        self::assertSame(['read'], array_column($query($ids[4], true)['clients'], 'assigned'));
        self::assertSame(1, $query($ids[4], true)['stats']['companies']);
        $db->update('companies', ['name' => 'Скрытое новое название'], ['id' => $companies[4]]);
        $manage = new \App\Company\Application\ManageAccountAction($db);
        $manage($ids[1], 'rename', $ids[5], 1, 'Партнёр', 'Причина');
        $events = $query($ids[1], true)['events'];
        self::assertNotContains('Скрытое новое название', array_column($events, 'name'));
        self::assertNull($events[0]['actor']);
        self::assertContains('Скрытое новое название', array_column($query($ids[2], false)['history'], 'name'));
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
