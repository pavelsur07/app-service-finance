<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\MoneyAccountDailyBalanceRow;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Enum\Accounts\MoneyAccountType;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'days', 'details'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'days', type: 'array', items: new OA\Items(type: 'object', required: ['date', 'closing'], properties: [
        new OA\Property(property: 'date', type: 'string', format: 'date'), new OA\Property(property: 'closing', type: 'string'),
    ])),
    new OA\Property(property: 'details', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string')),
])]
final readonly class AccountDailyBalancesResponse
{
    /** @param list<MoneyAccountDailyBalanceRow> $days */
    public function __construct(private MoneyAccount $account, private array $days, private \DateTimeImmutable $from, private \DateTimeImmutable $to, private string $previous)
    {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $a = $this->account;
        $details = match ($a->getType()) {
            MoneyAccountType::BANK => ['Банк' => $a->getBankName(), 'Расчётный счёт' => $a->getAccountNumber(), 'БИК' => $a->getBic(), 'Корреспондентский счёт' => $a->getCorrAccount(), 'IBAN' => $a->getIban()],
            MoneyAccountType::CASH => ['Где хранится' => $a->getLocation(), 'Ответственный' => $a->getResponsiblePerson()],
            default => ['Сервис' => $a->getProvider(), 'Номер кошелька' => $a->getWalletId()],
        };

        $days = [];
        $known = array_column($this->days, 'closingBalance', 'date');
        $closing = $this->previous;
        // На длинных промежутках без записей достаточно границ горизонтального отрезка.
        $compact = $this->from->diff($this->to)->days > 10000;
        for ($day = $this->from; $day <= $this->to; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $closing = $known[$date] ?? $closing;
            if (!$compact || $day == $this->from || $day == $this->to || isset($known[$date]) || isset($known[$day->modify('+1 day')->format('Y-m-d')])) {
                $days[] = ['date' => $date, 'closing' => $closing];
            }
        }

        return ['id' => $a->getId(), 'days' => $days, 'details' => (object) array_filter($details, static fn (?string $v): bool => null !== $v && '' !== $v)];
    }
}
