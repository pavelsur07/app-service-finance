<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Application\DTO\CreateCashTransferCommand;
use App\Cash\Application\DTO\CreateCashTransferResult;
use App\Cash\Application\Service\Category\CashflowSystemCategoryService;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Facade\CashFacade;
use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class CashTransferControllerTest extends WebTestCaseBase
{
    public function testCreatesShowsDeletesAndRestoresTransferPair(): void
    {
        $client = static::createClient();
        [$company, $user, $rubAccount, $usdAccount] = $this->fixtures();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', '/finance/cash-transfers/new');
        self::assertResponseIsSuccessful();
        self::assertSame(2, $crawler->filter('#cash_transfer_sourceAccount option:not([value=""])')->count());

        $form = $crawler->selectButton('Создать перевод')->form();
        $form['cash_transfer[occurredAt]'] = '2026-08-09';
        $form['cash_transfer[sourceAccount]'] = $rubAccount->getId();
        $form['cash_transfer[sourceAmount]'] = '9500,25';
        $form['cash_transfer[targetAccount]'] = $usdAccount->getId();
        $form['cash_transfer[targetAmount]'] = '100.00';
        $form['cash_transfer[description]'] = 'Покупка долларов';
        $values = $form->getPhpValues();
        $client->request($form->getMethod(), $form->getUri(), $values);

        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/finance/cash-transfers/[0-9a-f-]+$#', $location);

        $client->request($form->getMethod(), $form->getUri(), $values);
        self::assertResponseRedirects($location);
        self::assertCount(1, $this->em()->getRepository(CashTransfer::class)->findBy(['company' => $company]));

        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        // DS-Money: разряды — U+00A0, валюта — символом после числа.
        self::assertStringContainsString("9\u{00A0}500,25\u{00A0}₽", $crawler->filter('.card-body')->text());
        self::assertStringContainsString("100,00\u{00A0}$", $crawler->filter('.card-body')->text());
        self::assertStringContainsString('1 RUB = 0.010526', $crawler->filter('.card-body')->text());

        $transferId = basename($location);
        $this->em()->clear();
        $transfer = $this->em()->getRepository(CashTransfer::class)->find($transferId);
        self::assertInstanceOf(CashTransfer::class, $transfer);
        self::assertSame('9500.25', $transfer->getSourceTransaction()->getAmount());
        self::assertSame('100.00', $transfer->getTargetTransaction()->getAmount());
        $sourceTransactionId = (string) $transfer->getSourceTransaction()->getId();
        $standalone = new CashTransaction(
            Uuid::uuid4()->toString(),
            $transfer->getCompany(),
            $transfer->getSourceTransaction()->getMoneyAccount(),
            CashDirection::OUTFLOW,
            '1.00',
            'RUB',
            new \DateTimeImmutable('2026-08-09'),
        );
        $this->em()->persist($standalone);
        $this->em()->flush();

        $leg = $client->request('GET', '/finance/cash-transactions/'.$sourceTransactionId);
        self::assertResponseIsSuccessful();
        self::assertSame('show', $leg->filter('[data-island="cash-operation-pages"]')->attr('data-page'));
        $client->request('GET', '/api/cash/transactions/'.$sourceTransactionId);
        $card = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame($transferId, $card['transfer_id']);
        self::assertSame([false, false, null], [$card['actions']['edit'], $card['actions']['delete'], $card['actions']['create_document']]);

        $client->request('GET', '/finance/cash-transactions/'.$sourceTransactionId.'/splits');
        self::assertResponseRedirects($location);

        // Список: ноги перевода ведут на перевод и не выбираются (остров — по transfer_id).
        $transferId = substr((string) $location, \strlen('/finance/cash-transfers/'));
        $legs = static fn (array $items): array => array_values(array_filter($items, static fn (array $row): bool => null !== $row['transfer_id']));
        $all = $this->listItems($client, '');
        self::assertSame([$transferId, $transferId], array_column($legs($all), 'transfer_id'));
        $outflows = $this->listItems($client, '?direction=OUTFLOW');
        self::assertCount(1, $legs($outflows));
        self::assertCount(2, $outflows, 'Есть что выбрать: отдельная операция среди оттоков.');

        $crawler = $client->request('GET', $location);
        $this->submitConfirmTrigger($client, $crawler->filter('[data-confirm-submit="Удалить"][data-confirm-action$="/delete"]'));
        self::assertResponseRedirects('/finance/cash-transfers/deleted');

        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('RUB source', $crawler->filter('tbody')->text());

        // «Удалённые операции»: обе ноги ведут на перевод, по отдельности не восстанавливаются.
        $client->request('GET', '/api/cash/transactions/deleted');
        self::assertResponseIsSuccessful();
        /** @var array{items: list<array{transfer_id: string|null}>} $deletedTransactions */
        $deletedTransactions = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([$transferId, $transferId], array_column($deletedTransactions['items'], 'transfer_id'));

        $crawler = $client->request('GET', '/finance/cash-transfers/deleted');

        $client->submit($crawler->selectButton('Восстановить')->form());
        self::assertResponseRedirects($location);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Проведён', (string) $client->getResponse()->getContent());

        $this->em()->clear();
        $restored = $this->em()->getRepository(CashTransfer::class)->find($transferId);
        self::assertInstanceOf(CashTransfer::class, $restored);
        self::assertFalse($restored->isDeleted());
        self::assertFalse($restored->getSourceTransaction()->isDeleted());
        self::assertFalse($restored->getTargetTransaction()->isDeleted());

        $client->request('POST', $location.'/delete', ['_token' => 'invalid']);
        self::assertResponseRedirects($location);
        $this->em()->clear();
        $csrfProtected = $this->em()->getRepository(CashTransfer::class)->find($transferId);
        self::assertInstanceOf(CashTransfer::class, $csrfProtected);
        self::assertFalse($csrfProtected->isDeleted());
    }

    public function testOtherCompanyTransferIsNotReachable(): void
    {
        $client = static::createClient();
        [$company, $user] = $this->fixtures();
        [$foreignCompany, , $foreignSource, $foreignTarget] = $this->fixtures();
        $foreignTransfer = self::getContainer()->get(CashFacade::class)->createTransfer(
            new CreateCashTransferCommand(
                $foreignCompany->getId(),
                (string) $foreignSource->getId(),
                (string) $foreignTarget->getId(),
                '100.00',
                '100.00',
                new \DateTimeImmutable('2026-08-09'),
                'foreign-transfer-ui',
            ),
        );

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $client->request('GET', '/finance/cash-transfers/'.$foreignTransfer->transferId);

        self::assertResponseStatusCodeSame(404);
    }

    public function testEditsTransferInPlaceFromShowPage(): void
    {
        $client = static::createClient();
        [$company, $user, $rubAccount, $usdAccount] = $this->fixtures();
        $created = $this->createTransfer($company, $rubAccount, $usdAccount, 'edit-transfer-ui');
        self::assertInstanceOf(User::class, $user);
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $location = '/finance/cash-transfers/'.$created->transferId;

        $show = $client->request('GET', $location);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $show->filter('a[href="'.$location.'/edit"]'));

        $crawler = $client->request('GET', $location.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSame('9500.00', $crawler->filter('#cash_transfer_sourceAmount')->attr('value'));
        self::assertSame((string) $usdAccount->getId(), $crawler->filter('#cash_transfer_targetAccount option[selected]')->attr('value'));
        self::assertCount(1, $crawler->filter('#cash_transfer_expectedVersion'));
        self::assertCount(0, $crawler->filter('#cash_transfer_idempotencyKey'));

        $form = $crawler->selectButton('Сохранить перевод')->form();
        $form['cash_transfer[sourceAmount]'] = '10000,00';
        $form['cash_transfer[description]'] = 'Курс уточнён';
        $client->submit($form);

        self::assertResponseRedirects($location);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $transfer = $this->em()->getRepository(CashTransfer::class)->find($created->transferId);
        self::assertInstanceOf(CashTransfer::class, $transfer);
        self::assertSame($created->sourceTransactionId, (string) $transfer->getSourceTransaction()->getId());
        self::assertSame('10000.00', $transfer->getSourceTransaction()->getAmount());
        self::assertSame('Курс уточнён', $transfer->getTargetTransaction()->getDescription());
        self::assertSame(0, bccomp('0.01', (string) $transfer->getEffectiveRate(), 18));
    }

    public function testEditShowsConflictForStaleVersion(): void
    {
        $client = static::createClient();
        [$company, $user, $rubAccount, $usdAccount] = $this->fixtures();
        $created = $this->createTransfer($company, $rubAccount, $usdAccount, 'edit-transfer-stale');
        self::assertInstanceOf(User::class, $user);
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', '/finance/cash-transfers/'.$created->transferId.'/edit');
        $form = $crawler->selectButton('Сохранить перевод')->form();
        $form['cash_transfer[sourceAmount]'] = '9000.00';
        $form['cash_transfer[expectedVersion]'] = 'stale';
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Перевод изменён другим пользователем', (string) $client->getResponse()->getContent());
        $this->em()->clear();
        self::assertSame('9500.00', $this->em()->getRepository(CashTransfer::class)->find($created->transferId)?->getSourceTransaction()->getAmount());
    }

    public function testEditIsUnavailableForForeignOrDeletedTransfer(): void
    {
        $client = static::createClient();
        [$company, $user, $rubAccount, $usdAccount] = $this->fixtures();
        [$foreignCompany, , $foreignSource, $foreignTarget] = $this->fixtures();
        $foreign = $this->createTransfer($foreignCompany, $foreignSource, $foreignTarget, 'edit-transfer-foreign');
        $deleted = $this->createTransfer($company, $rubAccount, $usdAccount, 'edit-transfer-deleted');
        self::getContainer()->get(CashFacade::class)->deleteTransfer((string) $company->getId(), $deleted->transferId);
        self::assertInstanceOf(User::class, $user);
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $client->request('GET', '/finance/cash-transfers/'.$foreign->transferId.'/edit');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/finance/cash-transfers/'.$deleted->transferId.'/edit');
        self::assertResponseRedirects('/finance/cash-transfers/'.$deleted->transferId);
        $show = $client->followRedirect();
        self::assertCount(0, $show->filter('a[href$="/edit"]'));

        $archived = $this->createTransfer($company, $rubAccount, $usdAccount, 'edit-transfer-archived');
        $this->em()->clear();
        $usd = $this->em()->find(MoneyAccount::class, $usdAccount->getId());
        self::assertInstanceOf(MoneyAccount::class, $usd);
        $usd->setIsActive(false);
        $this->em()->flush();
        $client->request('GET', '/finance/cash-transfers/'.$archived->transferId.'/edit');
        self::assertResponseRedirects('/finance/cash-transfers/'.$archived->transferId);
        $client->followRedirect();
        self::assertStringContainsString('неактивен', (string) $client->getResponse()->getContent());
    }

    private function createTransfer(Company $company, MoneyAccount $source, MoneyAccount $target, string $key): CreateCashTransferResult
    {
        return self::getContainer()->get(CashFacade::class)->createTransfer(new CreateCashTransferCommand(
            (string) $company->getId(),
            (string) $source->getId(),
            (string) $target->getId(),
            '9500.00',
            '100.00',
            new \DateTimeImmutable('2026-08-09'),
            $key,
        ));
    }

    /** @return array{Company, object, MoneyAccount, MoneyAccount} */
    private function fixtures(): array
    {
        $suffix = substr(Uuid::uuid4()->toString(), 0, 8);
        $user = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail('cash-transfer-ui-'.$suffix.'@example.test')
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($user)
            ->withName('Cash transfer UI '.$suffix)
            ->build();
        $rubAccount = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->withName('RUB source '.$suffix)
            ->withCurrency('RUB')
            ->build()
            ->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));
        $usdAccount = MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->withName('USD target '.$suffix)
            ->withCurrency('USD')
            ->build()
            ->setOpeningBalanceDate(new \DateTimeImmutable('2026-01-01'));
        $project = new ProjectDirection(
            Uuid::uuid4()->toString(),
            $company,
            'Общий',
            ProjectDirection::CODE_GENERAL,
        );
        $center = new FinancialResponsibilityCenter(
            $company->getId(),
            FinancialResponsibilityCenter::CODE_GENERAL,
            FinancialResponsibilityCenter::NAME_GENERAL,
        );

        foreach ([$user, $company, $rubAccount, $usdAccount, $project, $center] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->persist(new FinancialResponsibilityCenterProject($company->getId(), $project, $center));
        $this->em()->flush();
        self::getContainer()->get(CashflowSystemCategoryService::class)->ensureStructure($company);
        $this->em()->flush();

        return [$company, $user, $rubAccount, $usdAccount];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listItems(KernelBrowser $client, string $query): array
    {
        $client->request('GET', '/api/cash/transactions'.$query);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['items'];
    }
}
