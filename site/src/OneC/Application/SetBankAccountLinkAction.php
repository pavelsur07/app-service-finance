<?php

declare(strict_types=1);

namespace App\OneC\Application;

use App\Cash\Facade\CashFacade;
use App\OneC\Entity\OneCBankAccount;
use App\OneC\Entity\OneCConnection;
use App\OneC\Exception\ConnectionNotFoundException;
use App\OneC\Facade\OneCFacade;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

final readonly class SetBankAccountLinkAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private OneCConnectionRepository $connections,
        private CashFacade $cash,
        private OneCFacade $oneC,
    ) {
    }

    public function __invoke(string $id, string $companyId, string $guid, ?string $target, string $actor): void
    {
        $this->em->wrapInTransaction(function () use ($id, $companyId, $guid, $target, $actor): void {
            $connection = $this->connections->lockForCompany($id, $companyId);
            $account = $this->em->find(OneCBankAccount::class, ['connection' => $connection->id, 'guid' => Uuid::fromString($guid)->toString()]);
            if (null === $account) {
                throw new ConnectionNotFoundException('Банковский счёт не найден.');
            }
            $this->em->refresh($account);
            $previous = $account->moneyAccountId;
            if ($previous === $target) {
                return;
            }
            if (null !== $target) {
                if (!$account->present || !$this->cash->lockAvailableStatementTarget($companyId, $target, $account->currency)) {
                    throw new \DomainException('Выберите активный денежный счёт в той же валюте без подключения к банку.');
                }
                if ($this->oneC->hasStatementLink($companyId, $target)) {
                    throw new \DomainException('Денежный счёт уже получает выписку из 1С.');
                }
            }
            $account->moneyAccountId = $target;
            $this->em->persist(new AuditLog($companyId, OneCConnection::class, $connection->id, AuditLogAction::UPDATE, [
                'bank_account' => $account->guid, 'money_account_id' => [$previous, $target],
            ], $actor));
        });
    }
}
