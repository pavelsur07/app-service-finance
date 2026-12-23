<?php

declare(strict_types=1);

namespace App\Cash\Message;

final readonly class ReconcilePaymentPlansMessage
{
    /** @param list<string> $ids Только изменённые планы или импортированные операции. Пусто для ночной сверки. */
    public function __construct(
        public string $companyId,
        public string $from,
        public string $to,
        public array $ids = [],
        public ?string $producerTransactionId = null,
    ) {
    }
}
