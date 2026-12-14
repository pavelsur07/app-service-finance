<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Message\EnqueueCashAutoRuleRun;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

#[\DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback]
final class CashTransactionAutoRuleApplyControllerTest extends WebTestCaseBase
{
    protected function tearDown(): void
    {
        (new \App\Tests\Support\Db\DbReset())->reset($this->em());
        parent::tearDown();
    }

    private const PAGE = '/finance/cash-transactions/auto-rule-apply';

    public function testFormPreviewsBeforeEnqueueingTheShownRun(): void
    {
        $client = static::createClient();
        $owner = UserBuilder::aUser()->withEmail('auto-rule-apply@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $today = new \DateTimeImmutable('today');
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withOccurredAt($today)->withAmount('1990.00')->build()->setDescription('HOSTKEY');
        foreach ([$owner, $company, $account, $category, $rule, $tx] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertInputValueSame('from', $today->format('Y').'-01-01');
        self::assertInputValueSame('to', $today->format('Y-m-d'));
        self::assertSelectorNotExists('form[data-rule-run-confirm]');
        $client->submit($crawler->selectButton('Рассчитать')->form());
        self::assertResponseRedirects();
        $previewPath = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::PAGE.'?run=', $previewPath);
        /** @var InMemoryTransport $transport */
        $transport = $client->getContainer()->get('messenger.transport.async_pipeline');
        self::assertSame([], $transport->getSent());
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-rule-run-results]', 'HOSTKEY');
        self::assertSelectorExists('[data-rule-run-results] a[href$="/'.$tx->getId().'"]');
        self::assertSelectorTextContains('[data-rule-run-results]', "1\u{00a0}990,00");
        $this->em()->clear();
        self::assertNull($this->em()->find(CashTransaction::class, $tx->getId())?->getCashflowCategory());

        $form = $crawler->selectButton('Подтвердить запуск')->form();
        $client->click($crawler->selectLink('Изменить выборку')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[data-rule-run-preview]');
        self::assertSelectorNotExists('form[data-rule-run-confirm]');
        self::assertInputValueSame('to', $today->format('Y-m-d'));

        $client->submit($form);
        self::assertResponseRedirects($previewPath);
        /** @var InMemoryTransport $queue */
        $queue = $client->getContainer()->get('messenger.transport.async_pipeline');
        self::assertCount(1, $queue->getSent());
        $message = $queue->getSent()[0]->getMessage();
        self::assertInstanceOf(EnqueueCashAutoRuleRun::class, $message);
        self::assertSame($company->getId(), $message->companyId);
        $client->followRedirect();
        self::assertSelectorTextContains('[data-rule-run-results]', 'В очереди');
    }

    public function testDirectPostRequiresRunPreview(): void
    {
        $client = static::createClient();
        $owner = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $client->request('POST', self::PAGE, ['mode' => 'safe']);
        self::assertResponseStatusCodeSame(403);
        /** @var InMemoryTransport $transport */
        $transport = $client->getContainer()->get('messenger.transport.async_pipeline');
        self::assertSame([], $transport->getSent());
    }
}
