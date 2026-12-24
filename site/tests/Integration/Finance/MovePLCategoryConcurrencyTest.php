<?php

declare(strict_types=1);

namespace App\Tests\Integration\Finance;

use App\Finance\Application\MovePLCategoryAction;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryMoveDirection;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;

final class MovePLCategoryConcurrencyTest extends PostgresResetTestCase
{
    private string $companyId;
    /** @var array<string, PLCategory> */
    private array $categories = [];
    private Connection $other;

    protected function setUp(): void
    {
        parent::setUp();

        $user = UserBuilder::aUser()->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $this->em->persist($user);
        $this->em->persist($company);
        foreach (['A' => 10, 'B' => 20, 'C' => 30] as $name => $sortOrder) {
            $this->categories[$name] = PLCategoryBuilder::aPLCategory()
                ->withId(\sprintf('00000000-0000-4000-8000-0000000000%d', $sortOrder))
                ->forCompany($company)->withName($name)->build()->setSortOrder($sortOrder);
            $this->em->persist($this->categories[$name]);
        }
        $this->em->flush();
        $this->companyId = (string) $company->getId();
        $this->other = DriverManager::getConnection($this->connection->getParams());
    }

    protected function tearDown(): void
    {
        $this->other->close();

        parent::tearDown();
    }

    public function testMoveUsesOrderCommittedByConcurrentMove(): void
    {
        // Параллельный запрос уже поменял A и B местами; в UnitOfWork — прежний порядок.
        $this->other->executeStatement("UPDATE pl_categories SET sort_order = CASE name WHEN 'A' THEN 20 ELSE 10 END WHERE name IN ('A', 'B')");

        $this->move('C');

        self::assertSame(['B' => 10, 'C' => 20, 'A' => 30], $this->order());
    }

    public function testMoveWaitsForAnySiblingLockedByConcurrentMove(): void
    {
        // A в обмене C и B не участвует: ждать её заставляет только блокировка всех соседей.
        $this->other->beginTransaction();
        $this->other->fetchOne("SELECT id FROM pl_categories WHERE name = 'A' FOR UPDATE");
        $this->connection->executeStatement("SET lock_timeout = '200ms'");

        try {
            $this->move('C');
            self::fail('Перемещение не дождалось блокировки соседней статьи.');
        } catch (DriverException $e) {
            self::assertSame('55P03', $e->getSQLState());
        } finally {
            $this->other->rollBack();
            $this->connection->executeStatement('RESET lock_timeout');
        }

        self::assertSame(['A' => 10, 'B' => 20, 'C' => 30], $this->order());
    }

    private function move(string $name): void
    {
        (self::getContainer()->get(MovePLCategoryAction::class))($this->categories[$name], $this->companyId, PLCategoryMoveDirection::UP);
    }

    /** @return array<string, int> */
    private function order(): array
    {
        return array_map(intval(...), $this->other->fetchAllKeyValue('SELECT name, sort_order FROM pl_categories ORDER BY sort_order'));
    }
}
