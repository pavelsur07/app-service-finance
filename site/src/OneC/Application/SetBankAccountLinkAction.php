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

    public function __invoke(string $id, string $companyId, string $guid, ?string $target, string $actor, ?\DateTimeImmutable $importFrom = null): void
    {
        // База отдаёт UUID в нижнем регистре, запрос может прислать в верхнем.
        $target = null === $target ? null : strtolower($target);
        $this->em->wrapInTransaction(function () use ($id, $companyId, $guid, $target, $actor, $importFrom): void {
            $connection = $this->connections->lockForCompany($id, $companyId);
            $account = $this->em->find(OneCBankAccount::class, ['connection' => $connection->id, 'guid' => Uuid::fromString($guid)->toString()]);
            if (null === $account) {
                throw new ConnectionNotFoundException('Банковский счёт не найден.');
            }
            $this->em->refresh($account);
            $previous = $account->moneyAccountId;
            $previousFrom = $account->importFrom?->format('Y-m-d');
            $from = null === $target ? null : $importFrom?->format('Y-m-d');
            if ($previous === $target && $previousFrom === $from) {
                return;
            }
            if (null !== $target) {
                if (!$account->present || !$this->cash->lockAvailableStatementTarget($companyId, $target, $account->currency)) {
                    throw new \DomainException('Выберите активный денежный счёт в той же валюте без подключения к банку.');
                }
                if ($previous !== $target && $this->oneC->hasStatementLink($companyId, $target)) {
                    throw new \DomainException('Денежный счёт уже получает выписку из 1С.');
                }
                // Импорт ищет повторы только среди операций 1С: история из файла, банка и ручного ввода задвоилась бы.
                $last = null === $from ? ($this->cash->lastOperationDatesFromOtherSources($companyId, 'onec', [$target])[$target] ?? null) : null;
                if (null !== $last) {
                    throw new \DomainException(sprintf('На денежном счёте уже есть операции до %s не из 1С. Укажите, с какой даты загружать выписку.', new \DateTimeImmutable($last)->format('d.m.Y')));
                }
            }
            $account->moneyAccountId = $target;
            $account->importFrom = null === $from ? null : $importFrom;
            $this->em->persist(new AuditLog($companyId, OneCConnection::class, $connection->id, AuditLogAction::UPDATE, [
                'bank_account' => $account->guid, 'money_account_id' => [$previous, $target], 'import_from' => [$previousFrom, $from],
            ], $actor));
        });
    }
}
