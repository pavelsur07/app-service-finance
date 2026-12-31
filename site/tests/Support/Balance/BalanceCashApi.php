<?php

declare(strict_types=1);

namespace App\Tests\Support\Balance;

use App\Balance\Application\ProcessCashPostingAction;
use App\Balance\Facade\BalanceFacade;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Книга со стандартными счетами, операции ДДС и запросы к `/api/balance/cash*`; подключать к WebTestCaseBase. */
trait BalanceCashApi
{
    use BalanceApi;

    private const string CASH = '/api/balance/cash';

    /** @return array{KernelBrowser, Company, array<string, string>} клиент владельца, компания, счета баланса по кодам */
    private function cashStarted(bool $opened = true, string $currency = 'RUB'): array
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company, $currency);

        return [$client, $company, $this->chart($company, $opened)];
    }

    /** @return array<string, string> */
    private function chart(Company $company, bool $opened = true): array
    {
        self::getContainer()->get(BalanceFacade::class)->ensureStandardChart((string) $company->getId());
        if ($opened) {
            $this->em()->getConnection()->executeStatement('UPDATE balance_books SET initialized=true WHERE company_id=?', [$company->getId()]);
        }

        return $this->em()->getConnection()->fetchAllKeyValue('SELECT code,id FROM balance_accounts WHERE company_id=?', [$company->getId()]);
    }

    private function category(Company $company, string $name, ?PaymentPlanType $type = PaymentPlanType::OUTFLOW, ?string $code = null): CashflowCategory
    {
        $category = new CashflowCategory(Uuid::uuid7()->toString(), $this->managed($company));
        $category->setName($name);
        if (null !== $type) {
            $category->setOperationType($type);
        }
        if (null !== $code) {
            $category->assignGroupCode($code);
        }
        $this->em()->persist($category);
        $this->em()->flush();

        return $category;
    }

    private function party(Company $company, string $name): Counterparty
    {
        $party = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($this->managed($company))->withIndex(random_int(10000, 99999))->withName($name)->build();
        $this->em()->persist($party);
        $this->em()->flush();

        return $party;
    }

    private function moneyAccount(Company $company, string $name = 'Расчётный счёт', string $currency = 'RUB'): MoneyAccount
    {
        $account = CashTransactionBuilder::aCashTransaction()->forCompany($this->managed($company))->withCurrency($currency)->build()->getMoneyAccount();
        $account->setName($name)->setCurrency($currency);
        $this->em()->persist($account);
        $this->em()->flush();

        return $account;
    }

    private function payment(MoneyAccount $account, string $amount, string $date, ?CashflowCategory $category = null, ?Counterparty $party = null, CashDirection $direction = CashDirection::OUTFLOW): CashTransaction
    {
        $payment = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($account->getCompany())->withMoneyAccount($account)->withCurrency($account->getCurrency())->withAmount($amount)
            ->withOccurredAt(new \DateTimeImmutable($date))->withDirection($direction)->withCashflowCategory($category)->build();
        $payment->setCounterparty($party);
        $this->em()->persist($payment);
        $this->em()->flush();

        return $payment;
    }

    /** @param array<string, string> $rules */
    private function rules(Company $company, array $rules, ?string $owner = null, int $revision = 1): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE balance_books SET cash_settings=? WHERE company_id=?', [json_encode(['revision' => $revision, 'owner' => $owner, 'rules' => $rules], \JSON_THROW_ON_ERROR), $company->getId()]);
    }

    /**
     * @return array<string, string>
     *
     * @phpstan-impure читает базу
     */
    private function savedRules(Company $company): array
    {
        $settings = $this->em()->getConnection()->fetchOne('SELECT cash_settings FROM balance_books WHERE company_id=?', [$company->getId()]);

        return $settings ? json_decode((string) $settings, true, 512, \JSON_THROW_ON_ERROR)['rules'] : [];
    }

    private function process(Company $company, CashTransaction $payment): void
    {
        self::getContainer()->get(ProcessCashPostingAction::class)((string) $company->getId(), (string) $payment->getId());
    }

    /**
     * @param list<string> $sources
     *
     * @return array<string, mixed>
     */
    private function assignment(int $revision, string $scope, ?CashflowCategory $category, ?Counterparty $party, array $sources, ?string $account, bool $inflow = false): array
    {
        return ['revision' => $revision, 'scope' => $scope, 'inflow' => $inflow, 'categoryId' => $category?->getId(), 'partyId' => $party?->getId(), 'sourceIds' => $sources, 'accountId' => $account];
    }

    private function managed(Company $company): Company
    {
        return $this->em()->find(Company::class, $company->getId()) ?? $company;
    }
}
