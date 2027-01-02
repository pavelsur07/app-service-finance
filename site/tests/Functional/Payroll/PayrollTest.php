<?php

declare(strict_types=1);

namespace App\Tests\Functional\Payroll;

use App\Company\Entity\ProjectDirection;
use App\Finance\Application\SoftDeleteDocumentAction;
use App\Payroll\Application\PayrollAction;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

final class PayrollTest extends WebTestCaseBase
{
    public function testPayrollPageAndActions(): void
    {
        $client = static::createClient();
        [$company,$actor,$employee] = $this->prepare();
        $user = $this->em()->getReference(\App\Company\Entity\User::class, $actor);
        self::assertNotNull($user);
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company);
        $page = $client->request('GET', '/payroll?month=2026-03');
        self::assertResponseIsSuccessful();
        $props = json_decode((string) $page->filter('[data-island="payroll"]')->attr('data-props'), true, 32, \JSON_THROW_ON_ERROR);
        self::assertSame('2026-03', $props['month']);
        $choices = $props['choices'];
        self::assertSame(array_keys($choices['categories']), array_column(array_filter($choices['categoryTree'], static fn (array $row): bool => $row['selectable']), 'id'));
        self::assertSame(array_keys($choices['projects']), array_column($choices['projectTree'], 'id'));
        $body = ['intent' => 'employee', 'employee' => $employee, 'version' => 0];
        $client->jsonRequest('POST', '/payroll/change', $body);
        self::assertResponseStatusCodeSame(403);
        $headers = ['HTTP_X_CSRF_TOKEN' => $props['csrf']];
        $client->jsonRequest('POST', '/payroll/change', $body, $headers);
        self::assertResponseStatusCodeSame(204);
        $client->jsonRequest('POST', '/payroll/change', ['intent' => 'save', 'month' => '2026-03', 'version' => 0, 'lines' => [['fixed' => '10']]], $headers);
        self::assertResponseStatusCodeSame(422);
        foreach (['save', 'post', 'cancel'] as $version => $intent) {
            $client->jsonRequest('POST', '/payroll/change', compact('version', 'intent') + ['month' => '2026-03', 'lines' => [$employee]], $headers);
            self::assertResponseStatusCodeSame(204);
            if ('post' === $intent) {
                $client->request('GET', '/api/finance/documents?type=PAYROLL&dateFrom=2026-03-01&dateTo=2026-03-31');
                self::assertResponseIsSuccessful();
                $items = json_decode((string) $client->getResponse()->getContent(), true, 32, \JSON_THROW_ON_ERROR)['items'];
                self::assertTrue($items[0]['payrollManaged']);
                self::assertStringNotContainsString($employee['name'], json_encode($items, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
                $client->request('GET', '/documents/'.$items[0]['documentId']);
                self::assertResponseIsSuccessful();
                $client->request('GET', '/api/finance/documents/'.$items[0]['documentId']);
                self::assertSame('/payroll?month=2026-03', json_decode((string) $client->getResponse()->getContent(), true, 32, \JSON_THROW_ON_ERROR)['links']['payroll']);
                $client->request('GET', '/documents/'.$items[0]['documentId'].'/edit');
                self::assertResponseStatusCodeSame(403);
            }
        }
        $page = $client->request('GET', '/payroll?month=2026-03&revision=2');
        $past = json_decode((string) $page->filter('[data-island="payroll"]')->attr('data-props'), true, 32, \JSON_THROW_ON_ERROR);
        self::assertSame('100.00', $past['sheet']['summary']['total']);
        self::assertTrue($past['historical']);
        $id = array_key_first($employee['shares']);
        $parent = $this->em()->getReference(ProjectDirection::class, $id);
        self::assertNotNull($parent);
        $this->em()->persist((new ProjectDirection(Uuid::uuid7()->toString(), $parent->getCompany(), 'Дочерний'))->setParent($parent));
        $this->em()->flush();
        $client->jsonRequest('POST', '/payroll/change', ['intent' => 'save', 'month' => '2026-04', 'version' => 0, 'lines' => [$employee]], $headers);
        self::assertResponseStatusCodeSame(422);
        $error = json_decode((string) $client->getResponse()->getContent(), true, 32, \JSON_THROW_ON_ERROR)['error'];
        self::assertSame('Выберите конкретный проект. Для общих сумм есть проект „Общий“', $error['fields'][$employee['id'].'.shares.'.$id]);
    }

    public function testFinanceOnlyCannotReadPersonalAmounts(): void
    {
        $client = static::createClient();
        [$id] = $this->prepare();
        $company = $this->em()->getReference(\App\Company\Entity\Company::class, $id);
        self::assertNotNull($company);
        $member = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new \App\Company\Entity\CompanyRole(Uuid::uuid7()->toString(), 'Finance', ['finance' => 'write'], $company);
        $this->em()->persist($member);
        $this->em()->persist($role);
        $this->em()->persist(\App\Tests\Builders\Company\CompanyMemberBuilder::aMember()->withCompany($company)->withUser($member)->withAccessRole($role)->build());
        $this->em()->flush();
        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $id);
        $client->request('GET', '/payroll');
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', '/payroll/change', ['intent' => 'save', 'version' => 0, 'month' => '2026-03', 'lines' => []], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'payroll_'.$id)]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testProjectGroup(): void
    {
        static::createClient();
        [$company, $actor, $employee] = $this->prepare();
        $action = static::getContainer()->get(PayrollAction::class);
        $action->employee($company, $employee, 0);
        $employee['bonus'] = '10';
        $id = array_key_first($employee['shares']);
        $employee['bonuses'] = [$id => '10'];
        $action->change($company, $actor, '2026-02', 0, 'save', [$employee]);
        $parent = $this->em()->getReference(ProjectDirection::class, $id);
        self::assertNotNull($parent);
        $this->em()->persist((new ProjectDirection(Uuid::uuid7()->toString(), $parent->getCompany(), 'Дочерний'))->setParent($parent));
        $this->em()->flush();
        $action->employee($company, $employee, 1);
        $action->change($company, $actor, '2026-02', 1, 'save', [$employee]);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Выберите конкретный проект. Для общих сумм есть проект „Общий“');
        $action->change($company, $actor, '2026-03', 0, 'save', [$employee]);
    }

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
        self::assertNotNull($again);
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
        self::assertNotNull($owner);
        $root = (new \App\Cash\Entity\Transaction\CashflowCategory(Uuid::uuid7()->toString(), $owner))->setName('Выплата');
        $root->assignGroupCode('OP_OUT_SALARY');
        $category = (new \App\Cash\Entity\Transaction\CashflowCategory(Uuid::uuid7()->toString(), $owner))->setName('Аванс')->setParent($root);
        $account = \App\Tests\Builders\Cash\MoneyAccountBuilder::aMoneyAccount()->forCompany($owner)->build();
        $tx = \App\Tests\Builders\Cash\CashTransactionBuilder::aCashTransaction()->forCompany($owner)->withMoneyAccount($account)->withAmount('100.00')->withDirection(\App\Cash\Enum\Transaction\CashDirection::OUTFLOW)->withCashflowCategory($category)->build();
        $recategorize = in_array($path, ['category', 'composition'], true);
        if ($recategorize) {
            $other = (new \App\Cash\Entity\Transaction\CashflowCategory(Uuid::uuid7()->toString(), $owner))->setName('Прочие');
            $this->em()->persist($other);
            $tx->setCashflowCategory($other)->replaceSplits([new \App\Cash\Entity\Transaction\CashTransactionSplit($tx, $other, '100.00', \App\Cash\Enum\Transaction\CashTransactionSplitSource::MANUAL)]);
        }
        foreach ([$root, $category, $account, $tx] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $action = static::getContainer()->get(PayrollAction::class);
        $employee['id'] = strtoupper($employee['id']);
        $action->employee($company, $employee, 0);
        $action->change($company, $actor, '2026-03', 0, 'save', [$employee]);
        $old = null;
        if ($recategorize || in_array($path, ['restore', 'split', 'previous', 'edit'], true)) {
            $old = (new \App\Finance\Entity\Document(Uuid::uuid7()->toString(), $owner))->setCashTransaction($tx)->setDate(new \DateTimeImmutable('2026-04-04'));
            $old->addOperation((new \App\Finance\Entity\DocumentOperation(Uuid::uuid7()->toString()))->setAmount('100')->setCategory($this->em()->getReference(\App\Finance\Entity\PLCategory::class, $employee['category']))->setProjectDirection($this->em()->getReference(ProjectDirection::class, array_key_first($employee['shares']))));
            $this->em()->persist($old);
            $this->em()->flush();
            if ($recategorize) {
                $action->change($company, $actor, '2026-03', 1, 'post');
                $this->expectExceptionMessage('документ ОПиУ');
                if ('category' === $path) {
                    $dto = \App\Cash\Application\DTO\CashTransactionDTO::fromTransaction($tx);
                    $dto->cashflowCategoryId = $category->getId();
                    static::getContainer()->get(\App\Cash\Application\Transaction\UpdateCashTransactionAction::class)($tx, $dto);
                } else {
                    $row = new \App\Cash\Application\DTO\CashTransactionSplitInput();
                    $row->amount = '100.00';
                    $row->cashflowCategoryId = $category->getId();
                    $input = new \App\Cash\Application\DTO\CashTransactionSplitsInput();
                    $input->rows = [$row];
                    static::getContainer()->get(\App\Cash\Application\Transaction\SaveCashTransactionSplitsAction::class)($tx, $input);
                }

                return;
            }
            if ('previous' === $path) {
                $this->expectExceptionMessage('из ДДС');
                $action->change($company, $actor, '2026-03', 1, 'post');

                return;
            }
            if ('edit' === $path) {
                $previous = static::getContainer()->get(\App\Finance\Facade\FinanceFacade::class)->salaryCashDocuments($company);
                $action->change($company, $actor, '2026-03', 1, 'post', [], PayrollAction::reviewKey($previous));
                $date = $old->getDate();
                $old->setDate(new \DateTimeImmutable('2026-03-31'));
                $this->expectExceptionMessage('Выплата отражается только в ДДС');
                static::getContainer()->get(\App\Finance\Application\UpdateManualDocumentAction::class)($old, $old->getStatus(), $date);

                return;
            }
            static::getContainer()->get(SoftDeleteDocumentAction::class)($company, (string) $old->getId());
            if ('split' === $path) {
                $tx->replaceSplits([
                    new \App\Cash\Entity\Transaction\CashTransactionSplit($tx, $root, '50.00', \App\Cash\Enum\Transaction\CashTransactionSplitSource::MANUAL),
                    new \App\Cash\Entity\Transaction\CashTransactionSplit($tx, $category, '50.00', \App\Cash\Enum\Transaction\CashTransactionSplitSource::MANUAL),
                ]);
                $this->em()->flush();
            }
        }
        $action->change($company, $actor, '2026-03', 1, 'post');
        $category->setAllowPlDocument('split' !== $path);
        $this->em()->flush();
        $this->expectExceptionMessage('Выплата отражается только в ДДС');
        if ('restore' === $path || 'split' === $path) {
            self::assertNotNull($old);
            static::getContainer()->get(\App\Finance\Application\RestoreDocumentAction::class)($company, (string) $old->getId());
        } else {
            static::getContainer()->get(\App\Cash\Application\Document\CreateDocumentFromTransactionAction::class)($tx, true);
        }
    }

    /** @return iterable<array{string}> */
    public static function paymentPaths(): iterable
    {
        foreach (['api', 'restore', 'previous', 'edit', 'split', 'category', 'composition'] as $path) {
            yield [$path];
        }
    }

    public function testSalaryCashCategoryMustExcludePl(): void
    {
        static::createClient();
        [$company,$actor,$employee] = $this->prepare();
        $owner = $this->em()->getReference(\App\Company\Entity\Company::class, $company);
        self::assertNotNull($owner);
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
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Проект');
        foreach ([$user, $company, $category, $project] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        return [(string) $company->getId(), (string) $user->getId(), ['id' => Uuid::uuid7()->toString(), 'name' => 'Тест', 'position' => '', 'category' => $category->getId(), 'center' => '', 'fixed' => '100', 'shares' => [$project->getId() => '100'], 'bonus' => '0', 'bonuses' => [], 'archived' => false]];
    }
}
