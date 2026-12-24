<?php

declare(strict_types=1);

namespace App\Tests\Unit\Company;

use App\Company\Application\CreateCompanyOwnerAccountAction;
use App\Company\Application\Service\CompanyOwnerMembershipCreator;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\User;
use App\Company\Event\CompanyCreatedEvent;
use App\Company\Message\SendRegistrationEmailMessage;
use App\Company\Repository\CompanyRoleRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CreateCompanyOwnerAccountActionTest extends TestCase
{
    public function testCreateBuildsOwnerCompanyMemberAndDispatchesRegistrationEmail(): void
    {
        $user = new User('11111111-1111-1111-1111-111111111111');

        $passwordHasher = $this->createMock(UserPasswordHasherInterface::class);
        $passwordHasher
            ->expects(self::once())
            ->method('hashPassword')
            ->with($user, 'plain-password')
            ->willReturn('hashed-password');

        $persisted = [];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager
            ->expects(self::exactly(6))
            ->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$persisted): void {
                $persisted[] = $entity;
            });
        // flush и событие — внутри одной транзакции: сбой подписчика (системные статьи Cash,
        // структура баланса) откатывает и компанию.
        $transaction = new \stdClass();
        $transaction->open = false;
        $entityManager
            ->expects(self::once())
            ->method('flush')
            ->willReturnCallback(static function () use ($transaction): void {
                self::assertTrue($transaction->open, 'flush() вне транзакции.');
            });
        $entityManager
            ->expects(self::once())
            ->method('wrapInTransaction')
            ->willReturnCallback(static function (callable $operation) use ($transaction, $entityManager): mixed {
                $transaction->open = true;
                try {
                    return $operation($entityManager);
                } finally {
                    $transaction->open = false;
                }
            });

        $bus = $this->createMock(MessageBusInterface::class);
        $bus
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static function (object $message) use ($user): bool {
                return $message instanceof SendRegistrationEmailMessage
                    && $message->userId === $user->getId()
                    && '' !== $message->companyId;
            }))
            ->willReturn(new Envelope(new \stdClass()));

        $dispatched = [];
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (object $event) use (&$dispatched, $transaction): object {
                self::assertTrue($transaction->open, 'CompanyCreatedEvent вне транзакции.');
                $dispatched[] = $event;

                return $event;
            });

        $creator = new CreateCompanyOwnerAccountAction(
            $passwordHasher,
            $entityManager,
            $bus,
            new CompanyOwnerMembershipCreator($entityManager, $this->createMock(CompanyRoleRepository::class)),
            $eventDispatcher,
            new \App\Company\Facade\CompanyModules($this->createStub(\Doctrine\DBAL\Connection::class), $this->createStub(EventDispatcherInterface::class)),
        );

        $company = ($creator)($user, 'plain-password', '  Acme LLC  ', true);

        self::assertCount(1, $dispatched);
        self::assertInstanceOf(CompanyCreatedEvent::class, $dispatched[0]);
        self::assertSame($company->getId(), $dispatched[0]->companyId);

        self::assertSame('hashed-password', $user->getPassword());
        self::assertContains('ROLE_COMPANY_OWNER', $user->getRoles());
        self::assertNotContains('ROLE_ADMIN', $user->getRoles());
        self::assertSame('Acme LLC', $company->getName());
        self::assertSame($user, $company->getUser());
        self::assertTrue($user->getCompanies()->contains($company));
        self::assertCount(6, $persisted);
        self::assertSame($user, $persisted[0]);
        self::assertSame($company, $persisted[1]);
        self::assertInstanceOf(CompanyMember::class, $persisted[2]);
        self::assertNotNull($persisted[2]->getId());
        self::assertTrue(Uuid::isValid($persisted[2]->getId()));
        self::assertSame($company, $persisted[2]->getCompany());
        self::assertSame($user, $persisted[2]->getUser());
        self::assertSame(CompanyMember::ROLE_OWNER, $persisted[2]->getRole());
    }

    public function testCreateWithoutRegistrationEmailStillCreatesOwnerCompanyMember(): void
    {
        $user = new User('22222222-2222-2222-2222-222222222222');

        $passwordHasher = $this->createMock(UserPasswordHasherInterface::class);
        $passwordHasher
            ->expects(self::once())
            ->method('hashPassword')
            ->with($user, 'plain-password')
            ->willReturn('hashed-password');

        $persisted = [];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager
            ->expects(self::exactly(6))
            ->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$persisted): void {
                $persisted[] = $entity;
            });
        $entityManager
            ->expects(self::once())
            ->method('flush');
        $entityManager
            ->method('wrapInTransaction')
            ->willReturnCallback(fn (callable $operation): mixed => $operation($entityManager));

        $bus = $this->createMock(MessageBusInterface::class);
        $bus
            ->expects(self::never())
            ->method('dispatch');

        $creator = new CreateCompanyOwnerAccountAction(
            $passwordHasher,
            $entityManager,
            $bus,
            new CompanyOwnerMembershipCreator($entityManager, $this->createMock(CompanyRoleRepository::class)),
            $this->createMock(EventDispatcherInterface::class),
            new \App\Company\Facade\CompanyModules($this->createStub(\Doctrine\DBAL\Connection::class), $this->createStub(EventDispatcherInterface::class)),
        );

        $company = ($creator)($user, 'plain-password', 'Acme LLC', false);

        self::assertInstanceOf(Company::class, $company);
        self::assertSame($user, $persisted[0]);
        self::assertSame($company, $persisted[1]);
        self::assertInstanceOf(CompanyMember::class, $persisted[2]);
        self::assertSame(CompanyMember::ROLE_OWNER, $persisted[2]->getRole());
    }

    public function testCreateCanSkipRegistrationEmailDispatch(): void
    {
        $user = new User('44444444-4444-4444-4444-444444444444');

        $passwordHasher = $this->createMock(UserPasswordHasherInterface::class);
        $passwordHasher
            ->expects(self::once())
            ->method('hashPassword')
            ->with($user, 'plain-password')
            ->willReturn('hashed-password');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager
            ->expects(self::exactly(6))
            ->method('persist');
        $entityManager
            ->expects(self::once())
            ->method('flush');
        $entityManager
            ->method('wrapInTransaction')
            ->willReturnCallback(fn (callable $operation): mixed => $operation($entityManager));

        $bus = $this->createMock(MessageBusInterface::class);
        $bus
            ->expects(self::never())
            ->method('dispatch');

        $creator = new CreateCompanyOwnerAccountAction(
            $passwordHasher,
            $entityManager,
            $bus,
            new CompanyOwnerMembershipCreator($entityManager, $this->createMock(CompanyRoleRepository::class)),
            $this->createMock(EventDispatcherInterface::class),
            new \App\Company\Facade\CompanyModules($this->createStub(\Doctrine\DBAL\Connection::class), $this->createStub(EventDispatcherInterface::class)),
        );

        $company = ($creator)($user, 'plain-password', 'Acme LLC', false);

        self::assertInstanceOf(Company::class, $company);
    }
}
