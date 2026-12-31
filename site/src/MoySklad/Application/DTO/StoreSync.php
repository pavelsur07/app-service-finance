<?php

declare(strict_types=1);

namespace App\MoySklad\Application\DTO;

use App\MoySklad\Enum\StoreBalanceStatus;

final readonly class StoreSync
{
    /** @param array<string,mixed> $row */
    public static function from(array $row): self
    {
        $run = StoreBalanceStatus::tryFrom($row['run'] ?? '');
        $reason = StoreBalanceStatus::errorLabel($row['error_reason']);
        [$status, $detail] = match (true) {
            !$row['enabled'] => ['off', 'Запись остатков выключена'],
            !$row['is_active'] => ['setup', 'Подключение отключено'],
            !$row['linked'] => ['setup', 'Свяжите склад со счётом Баланса'],
            null === $row['snapshot'] => ['setup', 'Нет снимка на выбранную дату'],
            'failed' === $row['state'] => ['error', 'Не удалось загрузить остатки'],
            'building' === $row['state'] || in_array($run, [StoreBalanceStatus::VALUING, StoreBalanceStatus::POSTING], true) => $row['stale'] ? ['error', 'Обработка задерживается'] : ['processing', 'Обрабатывается'],
            null === $run || StoreBalanceStatus::VALUED === $run => ['queued', 'Ожидает проведения'],
            in_array($run, [StoreBalanceStatus::POSTED, StoreBalanceStatus::UNCHANGED], true) => ['posted', $run->label()],
            'superseded' === $row['error_reason'] => ['excluded', $reason ?? 'Снимок заменён'],
            default => ['error', $reason ?? $run->label()],
        };

        return new self($row['id'], $row['name'], $row['snapshot'], $row['date'], $status, $detail, (int) $row['attempts'],
            'completed' === $row['state'] && 'error' === $status && $row['recent'] && in_array($run, [StoreBalanceStatus::PARTIAL, StoreBalanceStatus::FAILED, StoreBalanceStatus::SKIPPED], true));
    }

    private function __construct(public string $connection, public string $name, public ?string $snapshot, public ?string $date, public string $status, public string $detail, public int $attempts, public bool $retryable)
    {
    }
}
