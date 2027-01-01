<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Документ в списке «Документы баланса». */
#[OA\Schema(required: ['id', 'number', 'version', 'kind', 'status', 'date', 'reason', 'author', 'original', 'reversal', 'reversed', 'fromCash', 'cashSource', 'fromAccrual', 'accrualSource', 'accounts', 'lines', 'amount', 'uneven'])]
final readonly class BalanceJournalRow
{
    /**
     * @param BalanceJournalLink|null $original исходный документ сторно
     * @param BalanceJournalLink|null $reversal сторнирующий документ
     * @param bool $reversed сторно проведено
     * @param bool $fromCash документ создан операцией ДДС
     * @param string|null $cashSource операция ДДС — только с правом `manage`
     * @param bool $fromAccrual документ создан документом ОПиУ
     * @param string|null $accrualSource документ ОПиУ — только с правом `manage`
     * @param list<BalanceJournalAccount> $accounts первые строки документа
     * @param int $lines всего строк
     * @param string|null $amount оборот в минимальных единицах; null — строк нет или стороны не равны
     * @param bool $uneven строки есть, но стороны не равны
     */
    public function __construct(
        public string $id,
        public string $number,
        public int $version,
        #[OA\Property(type: 'string', enum: ['opening', 'operation', 'correction', 'reversal'])]
        public string $kind,
        #[OA\Property(type: 'string', enum: ['draft', 'posted'])]
        public string $status,
        #[OA\Property(type: 'string', format: 'date')]
        public string $date,
        public string $reason,
        public string $author,
        public ?BalanceJournalLink $original,
        public ?BalanceJournalLink $reversal,
        public bool $reversed,
        public bool $fromCash,
        public ?string $cashSource,
        public bool $fromAccrual,
        public ?string $accrualSource,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceJournalAccount::class)))]
        public array $accounts,
        public int $lines,
        public ?string $amount,
        public bool $uneven,
    ) {
    }

    /** @param array<string, mixed> $row строка `JournalQuery::page()` */
    public static function of(array $row, string $author, bool $manage): self
    {
        $key = (string) $row['request_key'];
        $fromCash = str_starts_with($key, 'cash:');
        $fromAccrual = str_starts_with($key, 'accrual:');
        $lines = (int) $row['line_count'];
        $even = 0 === bccomp((string) $row['left_sum'], (string) $row['right_sum'], 0);
        /** @var list<array{name: string, direction: string}> $accounts */
        $accounts = $row['accounts'];

        return new self(
            (string) $row['id'],
            (string) $row['number'],
            (int) $row['version'],
            (string) $row['kind'],
            (string) $row['status'],
            (string) $row['operation_date'],
            (string) $row['reason'],
            $author,
            null === $row['original_id'] ? null : new BalanceJournalLink((string) $row['original_id'], (string) $row['original_number']),
            null === $row['reversal_id'] ? null : new BalanceJournalLink((string) $row['reversal_id'], (string) $row['reversal_number']),
            (bool) $row['is_reversed'],
            $fromCash,
            $fromCash && $manage ? explode(':', $key)[1] : null,
            $fromAccrual,
            $fromAccrual && $manage ? explode(':', $key)[1] : null,
            array_map(static fn (array $account): BalanceJournalAccount => new BalanceJournalAccount($account['name'], $account['direction']), $accounts),
            $lines,
            $lines > 0 && $even ? (string) $row['left_sum'] : null,
            $lines > 0 && !$even,
        );
    }
}
