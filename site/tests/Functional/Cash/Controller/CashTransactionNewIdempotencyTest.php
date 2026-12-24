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
    use \App\Tests\Functional\Company\PartnerBrowser;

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
            $partner = UserBuilder::aUser()->withIndex(43)->withId(Uuid::uuid7()->toString())->build();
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
            $this->setClientSessionValue($client, 'partner_selection', [$actor, $company->getId(), $scope]);
            $blocked = '/api/partners/cash/'.$company->getId().'/'.$scope;
            foreach (['GET', 'POST'] as $method) {
                $client->request($method, $blocked);
                self::assertResponseStatusCodeSame(403);
            }
            $this->unlock($client);
            $url = '/api'.$this->command($client, 'select', ['company' => $company->getId(), 'scope' => $scope])['url'];
            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
            $client->request('POST', substr($url, 4), ['cash_transaction' => ['_token' => $data['form']['csrf']]]);
            self::assertResponseRedirects(substr($url, 4), 303);
            $key = $data['form']['key'];
            $headers = ['HTTP_X_CSRF_TOKEN' => $data['form']['csrf']];
            $values = ['idempotencyKey' => $key, 'occurredAt' => '2026-08-09', 'moneyAccount' => (string) $account->getId(), 'direction' => '1', 'amount' => '1500.00', 'projectDirection' => (string) $project->getId(), 'responsibilityCenterId' => (string) $center->getId()];
            $income = array_values(array_filter($data['form']['cashflowCategory'], static fn (array $item) => ($item['flow'] ?? null) === 'in' && !$item['disabled']));
            self::assertNotEmpty($income);
            $client->jsonRequest('POST', $url, ['cashflowCategory' => $income[0]['value']] + $values, $headers);
            self::assertResponseStatusCodeSame(422);
            $client->jsonRequest('POST', $url, $values);
            self::assertResponseStatusCodeSame(403);
            $client->jsonRequest('POST', $url, ['moneyAccount' => Uuid::uuid7()->toString()] + $values, $headers);
            self::assertResponseStatusCodeSame(422);
            for ($i = 0; $i < 2; ++$i) {
                $client->jsonRequest('POST', $url, $values, $headers);
                self::assertResponseIsSuccessful();
            }
            // Ответ потерялся, сумму записали иначе («1500») — это тот же повтор.
            $client->jsonRequest('POST', $url, ['amount' => '1500'] + $values, $headers);
            self::assertResponseIsSuccessful();
            foreach ([['amount' => '1700.00'], ['occurredAt' => '2026-08-10'], ['direction' => '0'], ['description' => 'Правка'], ['projectDirection' => '', 'responsibilityCenterId' => ''], ['cashflowCategory' => $this->outflowCategory($data['form']['cashflowCategory'])]] as $changed) {
                $client->jsonRequest('POST', $url, $changed + $values, $headers);
                self::assertResponseStatusCodeSame(409, (string) json_encode($changed));
                $error = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error'];
                self::assertSame('partner_transaction_already_saved', $error['code']);
                self::assertStringContainsString('09.08.2026, расход 1500.00 RUB', $error['message']);
            }
            // Автоправило уже сменило статью, проект и ЦФО: честный повтор — всё ещё повтор.
            $this->em()->getConnection()->executeStatement('UPDATE cash_transaction SET project_direction_id=NULL, responsibility_center_id=NULL, cashflow_category_id=? WHERE id=?', [$this->outflowCategory($data['form']['cashflowCategory']), $key]);
            $client->jsonRequest('POST', $url, $values, $headers);
            self::assertResponseIsSuccessful();
            self::assertSame(['1500.00'], $this->em()->getConnection()->fetchFirstColumn('SELECT amount FROM cash_transaction WHERE company_id=?', [$company->getId()]));
            self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM partner_history WHERE event='cash_entry'"));
            $this->em()->getConnection()->executeStatement("UPDATE companies SET finance_lock_before='2026-09-01' WHERE id=?", [$company->getId()]);
            $values['idempotencyKey'] = Uuid::uuid7()->toString();
            $client->jsonRequest('POST', $url, $values, $headers);
            self::assertResponseStatusCodeSame(422);
            self::assertTrue($this->em()->isOpen());
            unset($values['idempotencyKey']);
            $client->jsonRequest('POST', $url, $values, $headers);
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', '/company/active', ['_token' => $this->csrfToken($client, 'company_set_active'), 'company_id' => $own->getId()]);
            $client->jsonRequest('POST', $url, $values, $headers);
            self::assertResponseStatusCodeSame(403);
        } else {
            $client->loginUser($user);
            $this->setClientSessionValue($client, 'active_company_id', $company->getId());
            $crawler = $client->request('GET', '/finance/cash-transactions/new');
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
        }
        $ids = $this->em()->getConnection()->fetchFirstColumn(
            'SELECT id FROM cash_transaction WHERE company_id = :company',
            ['company' => $company->getId()],
        );
        self::assertSame([$key], $ids);
    }

    /** @param list<array<string, mixed>> $choices */
    private function outflowCategory(array $choices): string
    {
        foreach ($choices as $choice) {
            if ('out' === $choice['flow'] && !$choice['disabled']) {
                return (string) $choice['value'];
            }
        }
        self::fail('Нет доступной статьи расхода.');
    }
}
