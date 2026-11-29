<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Company\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class ChangeUserRoleAction
{
    public const LABELS = [
        'ROLE_ADMIN' => 'Администратор',
        'ROLE_COMPANY_OWNER' => 'Владелец компании',
        'ROLE_COMPANY_USER' => 'Сотрудник компании',
    ];

    public function __construct(private EntityManagerInterface $entityManager, private LoggerInterface $logger)
    {
    }

    public function assertAllowed(User $actor, User $target): void
    {
        $denial = self::denialReason($actor, $target);
        if (null !== $denial) {
            throw new AccessDeniedException($denial);
        }
    }

    public static function denialReason(User $actor, User $target): ?string
    {
        return match (true) {
            !\in_array('ROLE_SUPER_ADMIN', $actor->getRoles(), true) => 'Доступ запрещён.',
            $actor->getId() === $target->getId() => 'Вы не можете изменить собственные права.',
            \in_array('ROLE_SUPER_ADMIN', $target->getRoles(), true) => 'Права супер-администратора меняются только консольной командой.',
            default => null,
        };
    }

    public function __invoke(User $actor, User $target, ?string $role): void
    {
        if (null !== $role && !isset(self::LABELS[$role])) {
            throw new \InvalidArgumentException('Выбрана неизвестная роль.');
        }

        $previousRoles = $this->entityManager->wrapInTransaction(function () use ($actor, $target, $role): array {
            // Единый порядок блокировки исключает встречные блокировки при двух сменах роли.
            $users = [$actor, $target];
            usort($users, static fn (User $a, User $b): int => $a->getId() <=> $b->getId());
            foreach ($users as $user) {
                $this->entityManager->refresh($user, LockMode::PESSIMISTIC_WRITE);
            }
            $this->assertAllowed($actor, $target);
            $previousRoles = $target->getRoles();
            $target->setRoles(null === $role ? [] : [$role]);

            return $previousRoles;
        });

        $this->logger->info('Admin: роли пользователя изменены', [
            'actor_user_id' => $actor->getId(),
            'target_user_id' => $target->getId(),
            'roles_before' => $previousRoles,
            'roles_after' => $target->getRoles(),
        ]);
    }
}
