<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * «Создать документ ОПиУ» из операции ДДС: обычный путь создаёт документ; испорченная статья
 * ДДС со статьёй ОПиУ другой компании даёт сообщение и запись в лог, а не 500 и не документ
 * с чужой статьёй (инвариант Document, DocumentForeignReferenceException).
 */
final class CashTransactionCreatePnlDocumentTest extends WebTestCaseBase
{
    public function testConfirmedPairFromBothCardsAndApi(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$payment, $category] = $this->persistTransaction($company);
        $party = \App\Tests\Builders\Company\CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $this->em()->persist($party);
        $payment->setCounterparty($party);
        $refund = new CashTransaction(Uuid::uuid7()->toString(), $company, $payment->getMoneyAccount(), CashDirection::INFLOW, '1000.00', 'RUB', $payment->getOccurredAt());
        $refund->setCounterparty($party)->setCashflowCategory($category);
        $refund->replaceSplits([new CashTransactionSplit($refund, $category, '1000.00', CashTransactionSplitSource::MANUAL)]);
        $this->em()->persist($refund);
        $this->em()->flush();
        $this->em()->getConnection()->insert('cash_refund', ['company_id' => $company->getId(), 'original_id' => $payment->getId(), 'refund_id' => $refund->getId()]);
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $path = '/finance/cash-transactions/'.$refund->getId().'/refund-pl';
        foreach ([$payment, $refund] as $tx) {
            $client->request('GET', '/finance/cash-transactions/'.$tx->getId());
            self::assertSelectorExists('#refunds a[href="'.$path.'"]');
            self::assertSelectorNotExists('form[action$="/create-pnl-document"]');
        }
        $client->request('GET', '/finance/cash-transactions/'.$payment->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[action$="/create-pnl-document"]');
        $this->createFrom($client, $refund, false);
        self::assertResponseIsSuccessful();
        self::assertSame($path, json_decode((string) $client->getResponse()->getContent(), true)['redirect']);
        $client->request('POST', $path, ['choice' => 'reverse']);
        self::assertResponseStatusCodeSame(403);
        $page = $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#refund-pl', 'Создать расход и сторно');
        self::assertSame(0, $this->documentCount($payment));
        $client->submit($page->filter('button[value="reverse"]')->form());
        self::assertResponseRedirects($path);
        $client->followRedirect();
        self::assertSelectorTextContains('#refund-pl', 'Сторно подтверждено');
        self::assertSame(1, $this->documentCount($payment));
        self::assertSame(1, $this->documentCount($refund));
        $client->request('GET', '/finance/cash-transactions/'.$payment->getId());
        self::assertSelectorNotExists('#refunds form[action$="/unlink"]');
    }

    public function testDecisionProtectsLinkAndPayment(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$payment] = $this->persistTransaction($company);
        $refund = new CashTransaction(Uuid::uuid7()->toString(), $company, $payment->getMoneyAccount(), CashDirection::INFLOW, '500.00', 'RUB', $payment->getOccurredAt());
        $this->em()->persist($refund);
        $this->em()->flush();
        $db = $this->em()->getConnection();
        $db->insert('cash_refund', ['company_id' => $company->getId(), 'original_id' => $payment->getId(), 'refund_id' => $refund->getId()]);
        $db->insert('cash_refund_pl', ['company_id' => $company->getId(), 'refund_id' => $refund->getId(), 'decision' => 'exclude', 'actor_id' => $user->getId(), 'decided_at' => '2026-07-18']);
        $link = self::getContainer()->get(\App\Cash\Application\Transaction\LinkCashRefundAction::class);
        self::assertFalse($link((string) $company->getId(), (string) $payment->getId(), (string) $refund->getId(), false, ''));
        $this->expectException(\DomainException::class);
        self::getContainer()->get(\App\Cash\Application\Transaction\DeleteCashTransactionAction::class)($payment);
    }

    public function testStandaloneRefundCannotBePostedEvenWithConfirmation(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$refund] = $this->persistTransaction($company);
        $refund->setDirection(CashDirection::INFLOW);
        $this->em()->flush();
        $this->post($client, $user, $company, $refund);
        self::assertSame(0, $this->documentCount($refund));
        $this->createFrom($client, $refund, true);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->documentCount($refund));
    }

    public function testLinkedPaymentCannotBypassDecision(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$payment] = $this->persistTransaction($company);
        $refund = new CashTransaction(Uuid::uuid7()->toString(), $company, $payment->getMoneyAccount(), CashDirection::INFLOW, '500.00', 'RUB', $payment->getOccurredAt());
        $this->em()->persist($refund);
        $this->em()->flush();
        $this->em()->getConnection()->insert('cash_refund', ['company_id' => $company->getId(), 'original_id' => $payment->getId(), 'refund_id' => $refund->getId()]);
        $this->post($client, $user, $company, $payment);
        self::assertSame(0, $this->documentCount($payment));
        $this->createFrom($client, $payment, true);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->documentCount($payment));
    }

    public function testCreatesDocumentFromOwnReferences(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$tx] = $this->persistTransaction($company);

        $this->post($client, $user, $company, $tx);

        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression('#^/documents/[0-9a-f-]{36}/edit$#', $location);
        self::assertSame(1, $this->documentCount($tx));
    }

    public function testForeignPlCategoryOfCashflowCategoryShowsMessageInsteadOf500(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [, $foreign] = $this->prepareCompanyContext();
        [$tx, $cashflowCategory] = $this->persistTransaction($company);

        $foreignCategory = (new PLCategory(Uuid::uuid4()->toString(), $foreign))->setName('Чужая статья')->setFlow(PLFlow::EXPENSE);
        $this->em()->persist($foreignCategory);
        $this->em()->flush();
        // Сущность ДДС такую ссылку примет (это не её инвариант), но портим в БД напрямую:
        // так данные выглядели бы после ошибки в обход приложения.
        $this->em()->getConnection()->executeStatement(
            'UPDATE cashflow_categories SET pl_category_id = :pl WHERE id = :id',
            ['pl' => $foreignCategory->getId(), 'id' => $cashflowCategory->getId()],
        );
        $this->em()->clear();

        $this->post($client, $user, $company, $tx);

        self::assertResponseRedirects('/finance/cash-transactions/'.$tx->getId());
        self::assertSame(0, $this->documentCount($tx), 'Документ с чужой статьёй создан.');
        $client->followRedirect();
        self::assertStringContainsString('указан справочник другой компании', (string) $client->getResponse()->getContent());

        $this->createFrom($client, $tx, true);
        self::assertResponseStatusCodeSame(422);
        $error = json_decode((string) $client->getResponse()->getContent(), true)['error'];
        self::assertSame('cash_document_operation_not_allowed', $error['code']);
        self::assertStringContainsString('не принадлежит компании', $error['message']);
        self::assertSame(0, $this->documentCount($tx));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('confirmations')]
    public function testJsonRejectsMultiSplit(bool $confirmed): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$tx, $category] = $this->persistTransaction($company);
        $category->setAllowPlDocument(false);
        $other = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName('Other')->setAllowPlDocument(false);
        $this->em()->persist($other);
        $tx->replaceSplits([new CashTransactionSplit($tx, $category, '600', CashTransactionSplitSource::MANUAL), new CashTransactionSplit($tx, $other, '400', CashTransactionSplitSource::MANUAL)]);
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $this->createFrom($client, $tx, $confirmed);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('cash_transaction_multi_split', json_decode((string) $client->getResponse()->getContent(), true)['error']['code']);
        self::assertSame(0, $this->documentCount($tx));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('confirmations')]
    public function testSingleSplitJsonSuccessAndForbiddenCategory(bool $allowed): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$tx, $category] = $this->persistTransaction($company);
        $category->setAllowPlDocument($allowed);
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $this->createFrom($client, $tx, true);
        $response = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertResponseStatusCodeSame($allowed ? 200 : 422);
        if ($allowed) {
            self::assertSame(['success' => true, 'flash' => 'Документ ОПиУ создан.', 'document_id' => $this->em()->getConnection()->fetchOne('SELECT id FROM documents WHERE cash_transaction_id = ?', [$tx->getId()])], $response);
        } else {
            self::assertSame('cash_document_operation_not_allowed', $response['error']['code']);
        }
        self::assertSame($allowed ? 1 : 0, $this->documentCount($tx));
    }

    private function createFrom(KernelBrowser $client, CashTransaction $tx, bool $confirmed): void
    {
        $client->request('POST', '/api/cash/transactions/'.$tx->getId().'/create-from', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api'),
        ], json_encode(['confirmed' => $confirmed], \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<array{bool}> */
    public static function confirmations(): iterable
    {
        yield [false];
        yield [true];
    }

    public function testOrdinaryFormCanEditMultiSplitDescription(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        [$tx, $category] = $this->persistTransaction($company);
        $category->setAllowPlDocument(false);
        $other = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName('Other')->setAllowPlDocument(false);
        $this->em()->persist($other);
        $this->em()->flush();
        $input = new \App\Cash\Application\DTO\CashTransactionSplitsInput();
        foreach ([[$category->getId(), '600'], [$other->getId(), '400']] as [$id, $amount]) {
            $row = new \App\Cash\Application\DTO\CashTransactionSplitInput();
            $row->cashflowCategoryId = $id;
            $row->amount = $amount;
            $input->rows[] = $row;
        }
        self::getContainer()->get(\App\Cash\Application\Transaction\SaveCashTransactionSplitsAction::class)($tx, $input);
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $crawler = $client->request('GET', '/finance/cash-transactions/'.$tx->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-multi-split-notice] a[href$="/splits"]'));
        self::assertStringContainsString('Общую сумму, валюту и статью', $crawler->text());
        $form = $crawler->filter('form[name="cash_transaction"]')->form();
        $form['cash_transaction[description]'] = 'Description changed';
        $client->submit($form);
        self::assertResponseRedirects('/finance/cash-transactions/');
        $stored = $this->em()->getConnection()->fetchAssociative('SELECT amount, description FROM cash_transaction WHERE id = :id', ['id' => $tx->getId()]);
        self::assertIsArray($stored);
        self::assertSame('1000.00', $stored['amount']);
        self::assertSame('Description changed', $stored['description']);
    }

    private function post(KernelBrowser $client, User $user, Company $company, CashTransaction $tx): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $client->request('POST', '/finance/cash-transactions/'.$tx->getId().'/create-pnl-document', [
            '_token' => $this->csrfToken($client, 'create_pnl_document'.$tx->getId()),
        ]);
    }

    private function documentCount(CashTransaction $tx): int
    {
        return (int) $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM documents WHERE cash_transaction_id = :id',
            ['id' => $tx->getId()],
        );
    }

    /**
     * @return array{0: CashTransaction, 1: CashflowCategory}
     */
    private function persistTransaction(Company $company): array
    {
        $em = $this->em();
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'Main', 'RUB');
        $account->setOpeningBalance('0');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2026-07-01'));
        $plCategory = (new PLCategory(Uuid::uuid4()->toString(), $company))->setName('Выбытия')->setFlow(PLFlow::EXPENSE);
        $cashflowCategory = (new CashflowCategory(Uuid::uuid4()->toString(), $company))
            ->setName('Оплата услуг')
            ->setAllowPlDocument(true)
            ->setPlCategory($plCategory);
        $tx = new CashTransaction(Uuid::uuid4()->toString(), $company, $account, CashDirection::OUTFLOW, '1000.00', 'RUB', new \DateTimeImmutable('2026-07-18'));
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Проект');
        $tx->setDescription('Оплата')->setCashflowCategory($cashflowCategory)->setProjectDirection($project);
        $tx->replaceSplits([new CashTransactionSplit($tx, $cashflowCategory, $tx->getAmount(), CashTransactionSplitSource::MANUAL)]);

        foreach ([$account, $plCategory, $cashflowCategory, $project, $tx] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        return [$tx, $cashflowCategory];
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function prepareCompanyContext(): array
    {
        $em = $this->em();
        $user = UserBuilder::aUser()->withIndex(random_int(1000, 9999))->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(random_int(1000, 9999))->withOwner($user)->build();
        $em->persist($user);
        $em->persist($company);
        $em->flush();

        return [$user, $company];
    }
}
