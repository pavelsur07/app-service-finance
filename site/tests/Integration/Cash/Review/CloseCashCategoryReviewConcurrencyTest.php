<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Review;

use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Process\Process;

/**
 * Два закрытия одного периода (две вкладки или повтор формы) идут друг за другом под блокировкой проверки:
 * повтор того же ключа возвращает закрытую проверку, другой ключ видит сдвинутый период.
 */
final class CloseCashCategoryReviewConcurrencyTest extends IntegrationTestCase
{
    /** @return iterable<string, array{bool}> */
    public static function submissions(): iterable
    {
        yield 'повтор той же формы' => [true];
        yield 'вторая вкладка' => [false];
    }

    #[SkipDatabaseRollback]
    #[DataProvider('submissions')]
    public function testSecondCloseWaitsAndDoesNotCloseThePeriodTwice(bool $retry): void
    {
        $user = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail(sprintf('review-lock-%s@example.com', Uuid::uuid4()->toString()))->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($user)->withName('Lock')->build();
        $this->em->persist($user);
        $this->em->persist($company);
        $this->em->flush();
        $companyId = (string) $company->getId();
        $userId = (string) $user->getId();
        $query = new CashCategoryReviewQuery($this->connection);
        $from = $query->periodFrom($companyId, new \DateTimeImmutable());
        $to = $query->periodTo(new \DateTimeImmutable());
        $first = Uuid::uuid7()->toString();
        $second = $retry ? $first : Uuid::uuid7()->toString();
        $worker = new Process(
            [\PHP_BINARY, 'tests/Fixtures/Cash/close-category-review.php', $companyId, $userId, $second, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')],
            (string) self::getContainer()->getParameter('kernel.project_dir'),
            timeout: 20,
        );
        try {
            $this->connection->beginTransaction();
            self::getContainer()->get(CloseCashCategoryReviewAction::class)($companyId, $first, $from, $to, $userId);
            $worker->start();
            self::assertTrue($worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "ready\n")), $worker->getErrorOutput());

            $deadline = microtime(true) + 5;
            do {
                $waiting = (bool) $this->connection->fetchOne('SELECT 1 FROM pg_stat_activity WHERE application_name = ? AND pg_backend_pid() = ANY(pg_blocking_pids(pid))', ['category-review-'.$second]);
                if (!$waiting) {
                    usleep(10000);
                }
            } while (!$waiting && $worker->isRunning() && microtime(true) < $deadline);
            self::assertTrue($waiting, 'Второе закрытие должно ждать commit первого.');
            $this->connection->commit();

            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            self::assertStringContainsString($retry ? 'closed' : 'уже закрыта', $worker->getOutput());
            self::assertSame([$first], $this->connection->fetchFirstColumn('SELECT id FROM cash_category_review WHERE company_id = ?', [$companyId]));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if ($worker->isRunning()) {
                $worker->stop(0);
            }
            $this->connection->executeStatement('DELETE FROM cash_category_review WHERE company_id = ?', [$companyId]);
            $this->connection->executeStatement('DELETE FROM companies WHERE id = ?', [$companyId]);
            $this->connection->executeStatement('DELETE FROM "user" WHERE id = ?', [$userId]);
        }
    }
}
