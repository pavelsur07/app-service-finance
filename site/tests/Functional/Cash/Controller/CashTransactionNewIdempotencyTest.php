<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Application\Service\Category\CashflowSystemCategoryService;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/**
 * Двойная отправка формы создания транзакции ДДС: ключ повтора выдаётся при показе формы
 * и становится ID транзакции, вторая отправка возвращает уже созданную.
 */
final class CashTransactionNewIdempotencyTest extends WebTestCaseBase
{
    public function testSameFormSubmittedTwiceCreatesOneTransaction(): void
    {
        $this->submitTwice(false);
    }

    public function testPartnerWriteAndStaleSelection(): void
    {
        $this->submitTwice(true);
    }

    private function submitTwice(bool $delegated): void
    {
        $client = static::createClient();
        $suffix = substr(Uuid::uuid4()->toString(), 0, 8);
        $user = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('cash-new-'.$suffix.'@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($user)->withName('Cash new '.$suffix)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->withName('RUB '.$suffix)
            ->withCurrency('RUB')
            ->build()
            ->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Общий', ProjectDirection::CODE_GENERAL);
        $center = new FinancialResponsibilityCenter((string) $company->getId(), FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);
        foreach ([$user, $company, $account, $project, $center] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->persist(new FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center));
        $this->em()->flush();
        self::getContainer()->get(CashflowSystemCategoryService::class)->ensureStructure($company);
        $this->em()->flush();

        if ($delegated) {
            $partner = UserBuilder::aUser()->withIndex(43)->build();
            $own = CompanyBuilder::aCompany()->withIndex(43)->withOwner($partner)->build();
            $this->em()->persist($partner);
            $this->em()->persist($own);
            $this->em()->flush();
            $db = $this->em()->getConnection();
            $actor = (string) $partner->getId();
            $db->executeStatement('UPDATE owner_account SET outsourcer=true WHERE owner_id=?', [$actor]);
            $action = self::getContainer()->get(\App\Company\Application\PartnerAccessAction::class);
            $action->accept($user, $action->invite($actor, 'client', (string) $user->getEmail()), [(string) $company->getId() => 'write']);
            $scope = $db->fetchOne('SELECT id FROM partner_scope WHERE company_id=?', [$company->getId()]);
            $action->assign($actor, $scope, $actor, 'write');
            $client->loginUser($partner);
            $client->request('GET', '/partners');
            self::assertSelectorExists('a[href="/partners"]');
            $client->submitForm('Открыть ДДС');
            $crawler = $client->followRedirect();
        } else {
            $client->loginUser($user);
            $this->setClientSessionValue($client, 'active_company_id', $company->getId());
            $crawler = $client->request('GET', '/finance/cash-transactions/new');
        }
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Сохранить')->form();
        $key = (string) $form->getValues()['cash_transaction[idempotencyKey]'];
        self::assertTrue(Uuid::isValid($key));

        $form['cash_transaction[occurredAt]'] = '2026-08-09';
        $form['cash_transaction[moneyAccount]'] = (string) $account->getId();
        $form['cash_transaction[direction]'] = '1'; // Отток
        $form['cash_transaction[amount]'] = '1500.00';
        $form['cash_transaction[projectDirection]'] = (string) $project->getId();
        $form['cash_transaction[responsibilityCenterId]'] = (string) $center->getId();
        $values = $form->getPhpValues();

        $client->request($form->getMethod(), $form->getUri(), $values);
        self::assertResponseRedirects();
        $client->request($form->getMethod(), $form->getUri(), $values);
        self::assertResponseRedirects();

        if ($delegated) {
            self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM partner_history WHERE event='cash_entry'"));
            $this->em()->getConnection()->executeStatement("UPDATE companies SET finance_lock_before='2026-09-01' WHERE id=?", [$company->getId()]);
            $values['cash_transaction']['idempotencyKey'] = Uuid::uuid7()->toString();
            $client->request('POST', $form->getUri(), $values);
            self::assertResponseStatusCodeSame(422);
            self::assertTrue($this->em()->isOpen());
            unset($values['cash_transaction']['idempotencyKey']);
            $client->request('POST', $form->getUri(), $values);
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', '/company/active', ['company_id' => $own->getId()]);
            $client->request('POST', $form->getUri(), $values);
            self::assertResponseStatusCodeSame(403);
        }
        $ids = $this->em()->getConnection()->fetchFirstColumn(
            'SELECT id FROM cash_transaction WHERE company_id = :company',
            ['company' => $company->getId()],
        );
        self::assertSame([$key], $ids);
    }
}
