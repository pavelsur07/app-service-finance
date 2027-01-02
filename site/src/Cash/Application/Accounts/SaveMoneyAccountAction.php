<?php

declare(strict_types=1);

namespace App\Cash\Application\Accounts;

use App\Cash\Api\Request\SaveMoneyAccountRequest;
use App\Cash\Application\Service\Accounts\AccountBalanceProvider;
use App\Cash\Domain\Identifier\CanonicalUuid;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Exception\MoneyAccountInputException;
use App\Cash\Infrastructure\Lock\CashImportAccountLock;
use App\Cash\Repository\Accounts\MoneyAccountDailyBalanceRepository;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Service\Accounts\AccountBalanceService;
use App\Company\Entity\Company;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;

final readonly class SaveMoneyAccountAction
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MoneyAccountDailyBalanceRepository $balances,
        private AccountBalanceService $balanceService,
        private MoneyAccountRepository $accounts,
        private AccountBalanceProvider $provider,
        private CashImportAccountLock $imports,
        private ClockInterface $clock,
    ) {
    }

    public function createDraft(Company $company): MoneyAccount
    {
        return new MoneyAccount(Uuid::uuid7()->toString(), $company, MoneyAccountType::BANK, '', 'RUB');
    }

    public function existing(Company $company, string $id): MoneyAccount
    {
        return (CanonicalUuid::isValid($id) ? $this->accounts->findOneByIdAndCompanyId($id, (string) $company->getId()) : null)
            ?? throw new MoneyAccountInputException('Счёт не найден.', 'not_found');
    }

    private function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(0, 0);
    }

    public function __invoke(MoneyAccount $account, ?SaveMoneyAccountRequest $input = null): void
    {
        $this->entityManager->wrapInTransaction(function () use ($account, $input): void {
            $company = $account->getCompany();
            $db = $this->entityManager->getConnection();
            $companyId = (string) $company->getId();
            // Общий ключ сериализует назначения основного даже у двух новых счетов.
            $db->executeQuery("SELECT pg_advisory_xact_lock(hashtext('cash_accounts'),hashtext(?))", [$companyId]);
            $locks = [(string) $account->getId() => $account];
            if ($input->is_default ?? $account->isDefault()) {
                foreach ($this->accounts->findBy(['company' => $company, 'isDefault' => true]) as $previous) {
                    $locks[(string) $previous->getId()] = $previous;
                }
            }
            ksort($locks);
            foreach ($locks as $locked) {
                $this->balances->acquireRecalculationLock($locked);
            }
            $new = !$this->entityManager->contains($account);
            if (null !== $input) {
                if (!$new) {
                    $this->entityManager->refresh($account);
                }
                $this->apply($account, $input, $new);
            }
            if (!$account->isActive()) {
                throw new MoneyAccountInputException('Сначала откройте счёт снова.');
            }
            $params = [$companyId, $account->getId()];
            if ($db->fetchOne('SELECT 1 FROM money_account WHERE company_id=? AND id<>? AND name=?', [...$params, $account->getName()])) {
                throw new MoneyAccountInputException('Такое название уже занято.', fields: ['name' => 'Укажите другое название.']);
            }
            if ($account->isDefault()) {
                $db->executeStatement('UPDATE money_account SET is_default=false WHERE company_id=? AND id<>? AND is_default', $params);
            }
            $original = $this->entityManager->getUnitOfWork()->getOriginalEntityData($account);
            $changed = $new || !isset($original['openingBalanceDate']) || $original['openingBalanceDate']->format('Y-m-d') !== $account->getOpeningBalanceDate()->format('Y-m-d') || 0 !== bccomp($original['openingBalance'], $account->getOpeningBalance(), 2);
            $this->entityManager->persist($account);
            if ($changed) {
                $this->entityManager->flush();
                $this->balanceService->recalculateDailyRange($company, $account, $account->getOpeningBalanceDate(), $this->today());
                $this->entityManager->refresh($account);
            }
        });
    }

    private function apply(MoneyAccount $a, SaveMoneyAccountRequest $input, bool $new): void
    {
        $type = MoneyAccountType::from($input->type);
        if ((!$new && $input->currency !== $a->getCurrency()) || (null === FiatCurrency::tryFrom($input->currency) && ($new || MoneyAccountType::CRYPTO_WALLET !== $type))) {
            throw new MoneyAccountInputException('Недопустимая валюта счёта.', fields: ['currency' => 'Проверьте валюту.']);
        }
        if ($input->opening_balance_date > $this->today()->format('Y-m-d')) {
            throw new MoneyAccountInputException('Проверьте дату.', fields: ['opening_balance_date' => 'Дата ввода не может быть позже сегодняшнего дня.']);
        }
        $a->setType($type)->setName(trim($input->name))->setCurrency($input->currency)
            ->setOpeningBalance($input->opening_balance)->setOpeningBalanceDate(new \DateTimeImmutable($input->opening_balance_date))
            ->setMinimumSafeBalance('' === $input->minimum_safe_balance ? '0.00' : $input->minimum_safe_balance)->setIsDefault($input->is_default);
        if (MoneyAccountType::BANK === $type) {
            $a->setBankName($input->bank_name)
                ->setAccountNumber($this->digits('account_number', $input->account_number, $a->getAccountNumber(), 20))
                ->setBic($this->digits('bic', $input->bic, $a->getBic(), 9))
                ->setCorrAccount($this->digits('corr_account', $input->corr_account, $a->getCorrAccount(), 20));
            if (null !== $a->getIban() && null !== $input->iban) {
                $a->setIban($input->iban);
            }
        } elseif (MoneyAccountType::CASH === $type) {
            $a->setLocation($input->location)->setResponsiblePerson($input->responsible_person);
        } else {
            $a->setProvider($input->provider)->setWalletId($input->wallet_id);
        }
    }

    private function digits(string $field, ?string $value, ?string $old, int $length): ?string
    {
        if ($old === $value) {
            return $old;
        }
        $value = preg_replace('/\s+/u', '', $value ?? '');
        if ('' === $value || null === $value) {
            return null;
        }
        if (!ctype_digit($value) || strlen($value) !== $length) {
            throw new MoneyAccountInputException('Проверьте реквизиты.', fields: [$field => "Введите $length цифр."]);
        }

        return $value;
    }

    public function changeStatus(Company $company, string $id, bool $closed): MoneyAccount
    {
        $account = $this->existing($company, $id);

        return $this->entityManager->wrapInTransaction(function () use ($company, $account, $closed): MoneyAccount {
            $id = (string) $account->getId();
            $companyId = (string) $company->getId();
            if (!$this->imports->tryAcquireUntilCommit($companyId, $id)) {
                throw new \App\Cash\Exception\CashImportAccountBusyException('В этот счёт уже идёт импорт выписки. Повторите через минуту.');
            }
            $this->balances->acquireRecalculationLock($account);
            $locked = $this->accounts->lockOneByIdAndCompanyId($id, $companyId) ?? throw new MoneyAccountInputException('Счёт не найден.', 'not_found');
            if ($closed) {
                if (null !== $locked->getBankApiSource()) {
                    throw new MoneyAccountInputException('Сначала отключите счёт от банка.', 'account_bank_connected');
                }
                $balance = $this->provider->getClosingBalancesUpToDate($company, $this->today(), [$id])[$id] ?? '0.00';
                if (0 !== bccomp($balance, '0', 2)) {
                    throw new MoneyAccountInputException("На счёте $balance ".$locked->getCurrency().'. Закрыть можно только счёт с нулевым остатком.', 'account_not_empty');
                }
                $locked->setIsDefault(false);
            }

            return $locked->setIsActive(!$closed);
        });
    }
}
