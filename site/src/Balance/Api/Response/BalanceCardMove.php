<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Движение карточки: строка проведённого документа. */
#[OA\Schema(required: ['id', 'documentId', 'number', 'kind', 'date', 'reason', 'original', 'fromCash', 'fromAccrual', 'account', 'counterparts', 'moreCounterparts', 'change', 'balance'])]
final readonly class BalanceCardMove
{
    /**
     * @param BalanceJournalLink|null $original исходный документ сторно
     * @param bool $fromCash документ создан операцией ДДС
     * @param bool $fromAccrual документ создан документом ОПиУ
     * @param string $account название счёта строки
     * @param list<string> $counterparts первые счета противоположной стороны документа
     * @param int $moreCounterparts сколько ещё счетов на той стороне
     * @param string $change со знаком, минимальные единицы валюты книги
     * @param string $balance остаток после всего документа; отбор на него не влияет
     */
    public function __construct(
        public string $id,
        public string $documentId,
        public string $number,
        #[OA\Property(type: 'string', enum: ['operation', 'correction', 'reversal'])]
        public string $kind,
        #[OA\Property(type: 'string', format: 'date')]
        public string $date,
        public string $reason,
        public ?BalanceJournalLink $original,
        public bool $fromCash,
        public bool $fromAccrual,
        public string $account,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'))]
        public array $counterparts,
        public int $moreCounterparts,
        public string $change,
        public string $balance,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     * @param array{names: list<string>, total: int} $counterparts
     */
    public static function of(array $row, array $counterparts): self
    {
        return new self(
            (string) $row['id'],
            (string) $row['document_id'],
            (string) $row['number'],
            (string) $row['kind'],
            (string) $row['operation_date'],
            (string) $row['reason'],
            null === $row['original_id'] ? null : new BalanceJournalLink((string) $row['original_id'], (string) $row['original_number']),
            (bool) $row['from_cash'],
            (bool) $row['from_accrual'],
            (string) $row['account_name'],
            $counterparts['names'],
            $counterparts['total'] - \count($counterparts['names']),
            (string) $row['change'],
            (string) $row['balance'],
        );
    }
}
