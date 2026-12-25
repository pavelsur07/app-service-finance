<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payroll;

use App\Company\Entity\ProjectDirection;
use App\Payroll\Application\PayrollAction;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Process\Process;

final class ConcurrentPostTest extends PostgresResetTestCase
{
    public function testSecondPosterSeesCommittedDocument(): void
    {
        $owner = UserBuilder::aUser()->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $category = PLCategoryBuilder::aPLCategory()->forCompany($company)->build();
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Проект');
        foreach ([$owner, $company, $category, $project] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $id = (string) $company->getId();
        $actor = (string) $owner->getId();
        $employee = ['id' => Uuid::uuid7()->toString(), 'name' => 'Тест', 'category' => $category->getId(), 'center' => '', 'fixed' => '100', 'shares' => [$project->getId() => '100'], 'bonus' => '20', 'bonuses' => []];
        $action = self::getContainer()->get(PayrollAction::class);
        $action->employee($id, $employee, 0);
        $action->change($id, $actor, '2026-03', 0, 'save', [$employee]);
        $name = 'payroll_'.Uuid::uuid7();
        $process = new Process([\PHP_BINARY, 'tests/Fixtures/Payroll/post.php', $name, $id, $actor], (string) self::getContainer()->getParameter('kernel.project_dir'));
        $this->em->beginTransaction();
        try {
            $doc = $action->change($id, $actor, '2026-03', 1, 'post');
            $process->start();
            self::assertTrue($process->waitUntil(static fn (string $type, string $out): bool => str_contains($out, "ready\n")), $process->getErrorOutput());
            $deadline = microtime(true) + 8;
            do {
                usleep(20000);
                $waiting = (bool) $this->connection->fetchOne("SELECT 1 FROM pg_stat_activity WHERE application_name=? AND wait_event_type='Lock'", [$name]);
            } while (!$waiting && $process->isRunning() && microtime(true) < $deadline);
            self::assertTrue($waiting, $process->getErrorOutput());
            $this->em->commit();
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            self::assertSame($doc, trim(str_replace('ready', '', $process->getOutput())));
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM documents WHERE company_id=?', [$id]));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
    }
}
