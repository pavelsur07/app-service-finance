<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

/** Основной статус операции в разборе выписки: ровно один на операцию, порядок проверки — порядок case. */
enum CashAssignmentStatus: string
{
    case DELETED = 'deleted';
    case TRANSFER = 'transfer';
    case ASSIGNED = 'assigned';
    /** Без статьи (или с неразмеченной частью) в закрытом периоде. */
    case LOCKED = 'locked';
    /** Разбивка, в которой часть суммы осталась на «Нераспределено». */
    case PARTS = 'parts';
    /** Статьи нет, но есть документ ОПиУ: сначала его проверяют. */
    case DOCUMENT = 'document';
    case SUGGESTED = 'suggested';
    case UNASSIGNED = 'unassigned';

    /** Операция ещё требует статьи. */
    public function isOpen(): bool
    {
        return \in_array($this, [self::LOCKED, self::PARTS, self::DOCUMENT, self::SUGGESTED, self::UNASSIGNED], true);
    }

    public function isSelectable(): bool
    {
        return self::SUGGESTED === $this || self::UNASSIGNED === $this;
    }
}
