<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Application\DTO;

/**
 * Кабинет Ozon на выбранную дату экрана «Выплаты Ozon»: загруженные дни баланса (`firstDay`–`lastDay`, могут быть
 * пропуски) и расчёты на конец даты; `history` = null — остатка на эту дату нет, соседний день не подставляется.
 */
final readonly class OzonCabinetOnDate
{
    public function __construct(
        public string $connectionRef,
        public \DateTimeImmutable $firstDay,
        public \DateTimeImmutable $lastDay,
        public ?OzonCabinetPayouts $history,
    ) {
    }
}
