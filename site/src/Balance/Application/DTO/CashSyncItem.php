<?php

declare(strict_types=1);

namespace App\Balance\Application\DTO;

use App\Balance\Application\BalanceLedgerService;
use App\Cash\Application\DTO\BalanceSourceSummary;

final readonly class CashSyncItem
{
    private function __construct(public string $source, public string $status, public string $label, public ?string $detail = null, public ?string $document = null, public ?string $date = null, public string $action = 'settings', public ?BalanceSourceSummary $payment = null)
    {
    }

    /** @param array<string,mixed>|null $row */
    public static function from(string $source, bool $enabled, ?array $row, ?BalanceSourceSummary $payment = null): self
    {
        if (!$enabled) {
            return new self($source, 'off', 'Не подключено');
        }
        if (!$row) {
            return new self($source, 'excluded', 'Вне очереди', 'Проверьте дату начала учёта и сверку ДДС.');
        }
        $date = $payment->date ?? $row['operation_date'];
        $error = $row['failure'];
        if (null !== $row['due']) {
            if ('Ожидает даты операции.' === $error && $row['leased']) {
                return new self($source, 'queued', 'Ожидает даты операции', date: $date, payment: $payment);
            }
            if ($row['leased']) {
                return new self($source, 'processing', 'Обрабатывается', date: $date, payment: $payment);
            }

            return new self($source, 'queued', 'В очереди', $row['late'] ? 'Задержка более 5 минут. Задание будет подобрано автоматически.' : null, date: $date, payment: $payment);
        }
        if (null !== $error) {
            $setup = in_array($error, ['Нет связи с денежным счетом.', 'Выберите счет расчетов для каждой строки.', 'Счет расчетов недоступен.'], true);
            $action = match (true) {
                str_starts_with($error, 'Период закрыт') => 'periods',
                str_starts_with($error, BalanceLedgerService::NEGATIVE_BALANCE) => 'statement',
                default => 'settings',
            };

            return new self($source, $setup ? 'setup' : 'error', $setup ? 'Требуется настройка' : 'Ошибка', $error, date: $date, action: $action, payment: $payment);
        }

        return null === $row['document_id']
            ? new self($source, 'excluded', 'Исключено')
            : new self($source, 'posted', 'Проведено', document: $row['document_id'], date: $row['operation_date'], action: 'document');
    }
}
