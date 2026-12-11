<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

/**
 * Календарный месяц проверки статей ДДС: завершённый, не старше года.
 */
final readonly class CashCategoryReviewMonth
{
    private const CHOICES = 12;
    private const NAMES = ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];

    private function __construct(public \DateTimeImmutable $start)
    {
    }

    /** @return non-empty-list<self> от последнего завершённого */
    public static function choices(\DateTimeImmutable $now): array
    {
        $current = $now->modify('first day of this month')->setTime(0, 0);

        return array_map(
            static fn (int $ago): self => new self($current->modify(sprintf('-%d months', $ago))),
            range(1, self::CHOICES),
        );
    }

    /** Месяц из запроса (`Y-m`); недоступный — null. */
    public static function fromKey(mixed $key, \DateTimeImmutable $now): ?self
    {
        return array_find(self::choices($now), static fn (self $month): bool => $month->key() === $key);
    }

    public function key(): string
    {
        return $this->start->format('Y-m');
    }

    public function label(): string
    {
        return self::NAMES[(int) $this->start->format('n') - 1].' '.$this->start->format('Y');
    }

    /** Первый день следующего месяца. */
    public function next(): \DateTimeImmutable
    {
        return $this->start->modify('+1 month');
    }

    /** Последняя секунда месяца — конец периода закрытой проверки. */
    public function end(): \DateTimeImmutable
    {
        return $this->next()->modify('-1 second');
    }
}
