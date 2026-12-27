<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

use App\Cash\Entity\Transaction\CashTransaction;

/** Почему операция не попадает в пакет или не даёт отменить его. */
enum CashAssignmentObstacle: string
{
    case DELETED = 'deleted';
    case TRANSFER = 'transfer';
    case LOCKED = 'locked';
    case PARTS = 'parts';
    case ASSIGNED = 'assigned';
    case DOCUMENT = 'document';
    case CHANGED = 'changed';
    case LINKED = 'linked';

    public static function toAssign(CashTransaction $transaction, bool $isTransfer): ?self
    {
        $lock = $transaction->getCompany()->getFinanceLockBefore();

        return match (true) {
            $transaction->isDeleted() => self::DELETED,
            $isTransfer => self::TRANSFER,
            null !== $lock && $transaction->getOccurredAt()->format('Y-m-d') < $lock->format('Y-m-d') => self::LOCKED,
            $transaction->getSplits()->count() > 1 => self::PARTS,
            $transaction->getDocuments()->exists(static fn (int $key, \App\Finance\Entity\Document $document): bool => !$document->isDeleted()) => self::DOCUMENT,
            !$transaction->isUnallocated() || (null !== $transaction->getCashflowCategory() && $transaction->getSplits()->isEmpty()) => self::ASSIGNED,
            default => null,
        };
    }

    public function message(): string
    {
        return match ($this) {
            self::DELETED => 'Операция удалена.',
            self::TRANSFER => 'Это сторона перевода. Откройте связанный перевод.',
            self::LOCKED => 'Период закрыт.',
            self::PARTS => 'Операция разбита на части. Измените разбивку в карточке.',
            self::ASSIGNED => 'Статья уже назначена.',
            self::DOCUMENT => 'По операции есть документ ОПиУ. Сначала проверьте его.',
            self::CHANGED => 'Операция изменилась.',
            self::LINKED => 'У операции появилась новая связь.',
        };
    }
}
