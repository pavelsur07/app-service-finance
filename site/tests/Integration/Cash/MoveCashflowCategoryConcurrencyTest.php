<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash;

use App\Cash\Application\Category\MoveCashflowCategoryAction;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashflowCategoryMoveDirection;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;

final class MoveCashflowCategoryConcurrencyTest extends PostgresResetTestCase
{
    private string $companyId;
    /** @var array<string, CashflowCategory> */
    private array $categories = [];
    private Connection $other;

    protected function setUp(): void
    {
        parent::setUp();

        $user = UserBuilder::aUser()->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $this->em->persist($user);
        $this->em->persist($company);
        foreach (['A' => 10, 'B' => 20, 'C' => 30] as $name => $sort) {
            $this->categories[$name] = (new CashflowCategory(\sprintf('00000000-0000-4000-8000-0000000000%d', $sort), $company))->setName($name)->setSort($sort);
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
        $this->other->executeStatement("UPDATE cashflow_categories SET sort = CASE name WHEN 'A' THEN 20 ELSE 10 END WHERE name IN ('A', 'B')");

        $this->move('C');

        self::assertSame(['B' => 10, 'C' => 20, 'A' => 30], $this->order());
    }

    public function testMoveWaitsForTreeLock(): void
    {
        // Ту же блокировку дерева берут форма, загрузка из JSON, удаление и эталон группы.
        $this->other->beginTransaction();
        $this->other->executeQuery('SELECT pg_advisory_xact_lock(hashtext(:companyId))', ['companyId' => $this->companyId]);
        $this->connection->executeStatement("SET lock_timeout = '200ms'");

        try {
            $this->move('C');
            self::fail('Перемещение не дождалось блокировки дерева статей.');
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
        (self::getContainer()->get(MoveCashflowCategoryAction::class))($this->categories[$name], CashflowCategoryMoveDirection::UP);
    }

    /** @return array<string, int> */
    private function order(): array
    {
        return array_map(intval(...), $this->other->fetchAllKeyValue('SELECT name, sort FROM cashflow_categories ORDER BY sort'));
    }
}
