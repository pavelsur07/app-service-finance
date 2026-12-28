<?php

declare(strict_types=1);

namespace App\Tests\Unit\Company;

use App\Company\Entity\User;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use PHPUnit\Framework\TestCase;

final class UserSessionTest extends TestCase
{
    /** Токен входа одинаков, загрузил запрос компании пользователя или нет: иначе каждый запрос переписывает сессию. */
    public function testLoadedCompaniesDoNotChangeTheSessionCopy(): void
    {
        $user = UserBuilder::aUser()->build();
        $before = serialize($user);

        $user->addCompany(CompanyBuilder::aCompany()->withOwner($user)->build());

        self::assertSame($before, serialize($user));
        self::assertCount(1, $user->getCompanies());
        $restored = unserialize($before);
        self::assertInstanceOf(User::class, $restored);
        self::assertSame([$user->getId(), $user->getEmail(), $user->getRoles()], [$restored->getId(), $restored->getEmail(), $restored->getRoles()]);
        self::assertCount(0, $restored->getCompanies());
        self::assertNotSame($user->getPassword(), $restored->getPassword());
    }
}
