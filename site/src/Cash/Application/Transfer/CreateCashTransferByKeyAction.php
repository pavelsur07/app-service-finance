<?php

declare(strict_types=1);

namespace App\Cash\Application\Transfer;

use App\Cash\Application\DTO\CreateCashTransferCommand;
use App\Cash\Application\DTO\CreateCashTransferResult;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Exception\CashTransferAlreadySavedException;
use App\Cash\Repository\Transfer\CashTransferRepository;

/**
 * Создание перевода из формы по ключу повтора: повтор тех же данных возвращает записанный перевод,
 * другие данные с тем же ключом — 409. Коммитит CreateCashTransferAction.
 */
final readonly class CreateCashTransferByKeyAction
{
    public function __construct(private CreateCashTransferAction $create, private CashTransferRepository $transfers)
    {
    }

    public function __invoke(CreateCashTransferCommand $command): CreateCashTransferResult
    {
        $result = ($this->create)($command);
        if ($result->duplicate) {
            $saved = $this->transfers->findOneByIdAndCompanyId($result->transferId, $command->companyId)
                ?? throw new \LogicException('Записанный перевод не найден.');
            if (!self::matches($saved, $command)) {
                throw CashTransferAlreadySavedException::forTransfer($saved);
            }
        }

        return $result;
    }

    private static function matches(CashTransfer $saved, CreateCashTransferCommand $command): bool
    {
        $same = static fn (CashTransaction $leg, string $accountId, string $amount): bool => $leg->getMoneyAccount()->getId() === $accountId
            && 0 === bccomp($leg->getAmount(), $amount, 2)
            && $leg->getOccurredAt()->format('Y-m-d') === $command->occurredAt->format('Y-m-d')
            && $leg->getDescription() === $command->description;

        return !$saved->isDeleted()
            && $same($saved->getSourceTransaction(), $command->sourceAccountId, $command->sourceAmount)
            && $same($saved->getTargetTransaction(), $command->targetAccountId, $command->targetAmount);
    }
}
