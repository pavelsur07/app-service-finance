<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Одна операция ДДС. */
#[OA\Schema(required: ['id', 'date', 'inflow', 'amount', 'currency', 'digits', 'account', 'target', 'partyId', 'party', 'description', 'status', 'transactionId', 'targetTransactionId', 'documentId', 'editable', 'lines', 'parts'])]
final readonly class BalanceCashOperation
{
    /**
     * @param string $transactionId операция ДДС, у перевода — списание
     * @param bool $editable счёт можно назначить
     * @param list<BalanceCashLine> $lines
     * @param list<BalanceCashPart> $parts
     */
    public function __construct(
        public string $id,
        #[OA\Property(type: 'string', format: 'date')]
        public string $date,
        public bool $inflow,
        public string $amount,
        public string $currency,
        public int $digits,
        public string $account,
        public ?string $target,
        public ?string $partyId,
        public ?string $party,
        public string $description,
        public string $status,
        public string $transactionId,
        public ?string $targetTransactionId,
        public ?string $documentId,
        public bool $editable,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashLine::class)))]
        public array $lines,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashPart::class)))]
        public array $parts,
    ) {
    }
}
