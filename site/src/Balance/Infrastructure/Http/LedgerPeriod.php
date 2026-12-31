<?php

declare(strict_types=1);

namespace App\Balance\Infrastructure\Http;

use App\Balance\Application\CashPostingSettings;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use Symfony\Component\HttpFoundation\InputBag;

/** Период «Движений» и карточки. */
final readonly class LedgerPeriod
{
    public function __construct(public string $from, public string $to)
    {
        LedgerAmount::date($from);
        LedgerAmount::date($to);
        if ($from > $to) {
            throw new BalanceLedgerException('Начало периода позже окончания.');
        }
    }

    /** С начала месяца по сегодня, московские даты. */
    public static function thisMonth(): self
    {
        $today = CashPostingSettings::today();

        return new self(substr($today, 0, 8).'01', $today);
    }

    /** @param InputBag<string> $query */
    public static function fromQuery(InputBag $query): self
    {
        $default = self::thisMonth();

        return new self($query->getString('from', $default->from), $query->getString('to', $default->to));
    }

    /**
     * Период «Движений» вместо двух дат прежнего «Сравнения»: оно брало остаток на конец ранней даты,
     * поэтому начало сдвигается на день вперёд.
     */
    public static function fromCompared(string $first, string $second): self
    {
        $before = LedgerAmount::date(min($first, $second));
        LedgerAmount::date(max($first, $second));

        return $first === $second ? new self($first, $second) : new self($before->modify('+1 day')->format('Y-m-d'), max($first, $second));
    }
}
