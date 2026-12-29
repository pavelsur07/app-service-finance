<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/** Страницы одной операции ДДС — оболочки острова cash-operation-pages: данные остров берёт из /api/cash/transactions. */
final class CashOperationPageShellTest extends WebTestCaseBase
{
    private const string URL = '/finance/cash-transactions/';

    public function testPagesAreIslandShells(): void
    {
        $client = static::createClient();
        [$owner, $company, $tx] = $this->seed(9551);
        $this->login($client, $owner, $company);

        foreach ([
            ['new', 'new', 'Новая операция ДДС', 'Новая', []],
            [$tx->getId().'/edit', 'edit', 'Операция ДДС от 18.07.2026', 'Редактирование', ['id' => $tx->getId()]],
            [$tx->getId(), 'show', 'Операция ДДС от 18.07.2026', 'Просмотр', ['id' => $tx->getId()]],
            [$tx->getId().'/splits', 'splits', 'Разбивка операции по статьям', 'Разбивка', ['id' => $tx->getId()]],
            [$tx->getId().'/refund-pl', 'refund-pl', 'Возврат в ОПиУ', 'Возврат в ОПиУ', ['id' => $tx->getId()]],
        ] as [$url, $page, $title, $crumb, $props]) {
            $crawler = $client->request('GET', self::URL.$url.'?direction=OUTFLOW');

            self::assertResponseIsSuccessful();
            self::assertSame($title, trim($crawler->filter('title')->text()));
            self::assertSame($page, $crawler->filter('[data-island="cash-operation-pages"]')->attr('data-page'));
            self::assertSame(['Деньги', 'Операции ДДС', $crumb], $crawler->filter('.breadcrumb-item')->each(static fn (Crawler $n) => trim($n->text())));
            self::assertCount(1, $crawler->filter('.breadcrumb a[href="/finance/cash-transactions/?direction=OUTFLOW"]'));
            $actual = $this->props($client);
            self::assertNotSame('', $actual['csrfToken']);
            self::assertTrue($actual['canWrite']);
            self::assertSame($props, array_diff_key($actual, ['csrfToken' => 1, 'canWrite' => 1]));
        }
    }

    public function testReaderGetsReadOnlyShell(): void
    {
        $client = static::createClient();
        [, $company, $tx] = $this->seed(9552);
        $reader = UserBuilder::aUser()->withIndex(9553)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Читатель', ['finance' => 'read'], $company);
        foreach ([$reader, $role, CompanyMemberBuilder::aMember()->withCompany($company)->withUser($reader)->withAccessRole($role)->build()] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $reader, $company);

        foreach (['new', $tx->getId(), $tx->getId().'/edit', $tx->getId().'/splits', $tx->getId().'/refund-pl'] as $url) {
            $client->request('GET', self::URL.$url);
            self::assertResponseIsSuccessful();
            self::assertFalse($this->props($client)['canWrite'], (string) $url);
        }
    }

    public function testForeignAndMalformedIdsAreNotFoundAndHtmlPostIsGone(): void
    {
        $client = static::createClient();
        [, , $foreign] = $this->seed(9554);
        [$owner, $company, $tx] = $this->seed(9555);
        $this->login($client, $owner, $company);

        foreach ([$foreign->getId(), $foreign->getId().'/edit', $foreign->getId().'/splits', $foreign->getId().'/refund-pl', str_repeat('-', 36), str_repeat('-', 36).'/edit'] as $url) {
            $client->request('GET', self::URL.$url);
            self::assertResponseStatusCodeSame(404, (string) $url);
        }
        foreach (['new', $tx->getId(), $tx->getId().'/edit', $tx->getId().'/splits', $tx->getId().'/refund-pl'] as $url) {
            $client->request('POST', self::URL.$url);
            self::assertResponseStatusCodeSame(405, (string) $url);
        }
    }

    public function testTransferLegOpensCardInsteadOfForm(): void
    {
        $client = static::createClient();
        [$owner, $company, $tx] = $this->seed(9556, true);
        $target = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName('Второй')->build();
        $income = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($company)->withMoneyAccount($target)
            ->withDirection(CashDirection::INFLOW)->withOccurredAt($tx->getOccurredAt())->asTransfer()->build();
        foreach ([$target, $income, new CashTransfer(Uuid::uuid7()->toString(), $company, $tx, $income, 'transfer-9556')] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', self::URL.$tx->getId().'/edit');

        self::assertResponseRedirects(self::URL.$tx->getId());
    }

    /** @return array<string, mixed> */
    private function props(KernelBrowser $client): array
    {
        $props = json_decode((string) $client->getCrawler()->filter('[data-island="cash-operation-pages"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);

        return $props;
    }

    /** @return array{User, Company, CashTransaction} */
    private function seed(int $index, bool $transfer = false): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->build();
        $builder = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($company)->withMoneyAccount($account)->withOccurredAt(new \DateTimeImmutable('2026-07-18'));
        $tx = ($transfer ? $builder->asTransfer() : $builder)->build();
        foreach ([$owner, $company, $account, $tx] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        return [$owner, $company, $tx];
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }
}
