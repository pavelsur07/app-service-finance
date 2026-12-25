<?php

declare(strict_types=1);

namespace App\Tests\Functional\Payroll;

use App\Finance\Application\SoftDeleteDocumentAction;
use App\Payroll\Application\PayrollAction;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

final class PayrollTest extends WebTestCaseBase
{
    public function testLifecycle(): void
    {
        static::createClient();
        [$company,$actor,$employee] = $this->prepare();
        $action = static::getContainer()->get(PayrollAction::class);
        $db = $this->em()->getConnection();
        $action->employee($company, $employee, 0);
        $employee['bonus'] = '20';
        $month = '2026-02';
        $action->change($company, $actor, $month, 0, 'save', [$employee]);
        $employee['fixed'] = '200';
        $action->employee($company, $employee, 1);
        $doc = $action->change($company, $actor, $month, 1, 'post');
        self::assertNotNull($doc);
        self::assertTrue(static::getContainer()->get(\App\Payroll\Facade\PayrollFacade::class)->hasPostedSheet($company));
        self::assertSame($doc, $action->change($company, $actor, $month, 1, 'post'));
        self::assertSame('120.00', $db->fetchOne('SELECT SUM(amount) FROM document_operations WHERE document_id=?', [$doc]));
        self::assertSame('2026-02-28', $db->fetchOne('SELECT date::date FROM documents WHERE id=?', [$doc]));
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM documents WHERE company_id=? AND source=?', [$company, 'payroll']));
        $balance = 'SELECT COALESCE(SUM(amount_expense),0) FROM pl_daily_totals WHERE company_id=?';
        self::assertSame('120.00', $db->fetchOne($balance, [$company]));
        $action->change($company, $actor, $month, 2, 'cancel');
        self::assertFalse(static::getContainer()->get(\App\Payroll\Facade\PayrollFacade::class)->hasPostedSheet($company));
        self::assertSame('0', (string) $db->fetchOne($balance, [$company]));
        self::assertNotNull($db->fetchOne('SELECT deleted_at FROM documents WHERE id=?', [$doc]));
        $again = $action->change($company, $actor, $month, 3, 'post');
        self::assertNotSame($doc, $again);
        $this->expectException(\DomainException::class);
        static::getContainer()->get(SoftDeleteDocumentAction::class)($company, $again);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('paymentPaths')]
    public function testPaymentCannotDuplicateExpense(string $path): void
    {
        static::createClient();
        [$company,$actor,$employee] = $this->prepare();
        $owner = $this->em()->getReference(\App\Company\Entity\Company::class, $company);
        $root = (new \App\Cash\Entity\Transaction\CashflowCategory(Uuid::uuid7()->toString(), $owner))->setName('Выплата');
        $root->assignGroupCode('OP_OUT_SALARY');
        $category = (new \App\Cash\Entity\Transaction\CashflowCategory(Uuid::uuid7()->toString(), $owner))->setName('Аванс')->setParent($root);
        $account = \App\Tests\Builders\Cash\MoneyAccountBuilder::aMoneyAccount()->forCompany($owner)->build();
        $tx = \App\Tests\Builders\Cash\CashTransactionBuilder::aCashTransaction()->forCompany($owner)->withMoneyAccount($account)->withAmount('100.00')->withDirection(\App\Cash\Enum\Transaction\CashDirection::OUTFLOW)->withCashflowCategory($category)->build();
        foreach ([$root, $category, $account, $tx] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $action = static::getContainer()->get(PayrollAction::class);
        $employee['id'] = strtoupper($employee['id']);
        $action->employee($company, $employee, 0);
        $action->change($company, $actor, '2026-03', 0, 'save', [$employee]);
        if ('restore' === $path || 'previous' === $path) {
            $old = (new \App\Finance\Entity\Document(Uuid::uuid7()->toString(), $owner))->setCashTransaction($tx)->setDate(new \DateTimeImmutable('2026-04-04'));
            $old->addOperation((new \App\Finance\Entity\DocumentOperation(Uuid::uuid7()->toString()))->setAmount('100')->setCategory($this->em()->getReference(\App\Finance\Entity\PLCategory::class, $employee['category']))->setProjectDirection($this->em()->getReference(\App\Company\Entity\ProjectDirection::class, array_key_first($employee['shares']))));
            $this->em()->persist($old);
            $this->em()->flush();
            if ('previous' === $path) {
                $this->expectExceptionMessage('из ДДС');
                $action->change($company, $actor, '2026-03', 1, 'post');

                return;
            }
            static::getContainer()->get(SoftDeleteDocumentAction::class)($company, (string) $old->getId());
        }
        $action->change($company, $actor, '2026-03', 1, 'post');
        $category->setAllowPlDocument(true);
        $this->em()->flush();
        $this->expectExceptionMessage('Выплата отражается только в ДДС');
        if ('restore' === $path) {
            static::getContainer()->get(\App\Finance\Application\RestoreDocumentAction::class)($company, (string) $old->getId());
        } elseif ('api' === $path) {
            static::getContainer()->get(\App\Cash\Application\Document\CreateDocumentFromTransactionAction::class)($tx, true);
        } else {
            static::getContainer()->get(\App\Cash\Application\Document\CreatePnlDocumentFromTransactionAction::class)($tx);
        }
    }

    public static function paymentPaths(): iterable
    {
        foreach (['api', 'html', 'restore', 'previous'] as $path) {
            yield [$path];
        }
    }

    public function testSalaryCashCategoryMustExcludePl(): void
    {
        static::createClient();
        [$company,$actor,$employee] = $this->prepare();
        $owner = $this->em()->getReference(\App\Company\Entity\Company::class, $company);
        $category = new \App\Cash\Entity\Transaction\CashflowCategory(Uuid::uuid7()->toString(), $owner);
        $category->setName('Выплата')->setAllowPlDocument(true);
        $category->assignGroupCode('OP_OUT_SALARY');
        $this->em()->persist($category);
        $this->em()->flush();
        $action = static::getContainer()->get(PayrollAction::class);
        $action->employee($company, $employee, 0);
        $action->change($company, $actor, '2026-03', 0, 'save', [$employee]);
        $this->expectExceptionMessage('отключите создание документов');
        $action->change($company, $actor, '2026-03', 1, 'post');
    }

    public function testStaleDraftCannotOverwriteOrPostNewerAmounts(): void
    {
        static::createClient();
        [$company,$actor,$employee] = $this->prepare();
        $action = static::getContainer()->get(PayrollAction::class);
        $action->employee($company, $employee, 0);
        $action->change($company, $actor, '2026-03', 0, 'save', [$employee]);
        $employee['bonus'] = '500';
        $action->change($company, $actor, '2026-03', 1, 'save', [$employee]);
        $this->expectExceptionMessage('Ведомость изменилась');
        $action->change($company, $actor, '2026-03', 1, 'post');
    }

    public function testOtherCompanyCategoryRejected(): void
    {
        static::createClient();
        [$company,,$employee] = $this->prepare();
        [,, $other] = $this->prepare();
        $employee['category'] = $other['category'];
        $this->expectExceptionMessage('расходную статью');
        static::getContainer()->get(PayrollAction::class)->employee($company, $employee, 0);
    }

    public function testUnknownEmployeeRejected(): void
    {
        static::createClient();
        [$company,$actor,$employee] = $this->prepare();
        $this->expectException(\DomainException::class);
        static::getContainer()->get(PayrollAction::class)->change($company, $actor, '2026-01', 0, 'save', [$employee]);
    }

    /** @return array{string,string,array<string,mixed>} */
    private function prepare(): array
    {
        $user = UserBuilder::aUser()->withIndex(random_int(1000, 9999))->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(random_int(1000, 9999))->withOwner($user)->build();
        $category = PLCategoryBuilder::aPLCategory()->forCompany($company)->build();
        $project = new \App\Company\Entity\ProjectDirection(Uuid::uuid7()->toString(), $company, 'Проект');
        foreach ([$user, $company, $category, $project] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        return [(string) $company->getId(), (string) $user->getId(), ['id' => Uuid::uuid7()->toString(), 'name' => 'Тест', 'position' => '', 'category' => $category->getId(), 'center' => '', 'fixed' => '100', 'shares' => [$project->getId() => '100'], 'bonus' => '0', 'bonuses' => [], 'archived' => false]];
    }
}
