<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Infrastructure\Query\CashRefundQuery;
use OpenApi\Attributes as OA;

/**
 * Возвраты операции. Связь ведёт к другой операции пары: дата и сумма — её.
 *
 * @phpstan-import-type Link from CashRefundQuery
 * @phpstan-import-type Candidate from CashRefundQuery
 */
#[OA\Schema(
    schema: 'CashTransactionRefundsResponse',
    required: ['visible', 'can_link', 'amount', 'currency', 'links', 'candidates', 'page', 'has_more'],
    properties: [
        new OA\Property(property: 'visible', description: 'false — перевод или удалённая операция', type: 'boolean'),
        new OA\Property(property: 'can_link', type: 'boolean'),
        new OA\Property(property: 'amount', description: 'Сумма открытой операции на момент подбора', type: 'string'),
        new OA\Property(property: 'currency', type: 'string'),
        new OA\Property(property: 'links', type: 'array', items: new OA\Items(required: ['original_id', 'refund_id', 'is_original', 'occurred_at', 'amount', 'remaining', 'decision', 'can_review', 'can_unlink'], properties: [
            new OA\Property(property: 'original_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'refund_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'is_original', description: 'Открытая операция — исходная оплата', type: 'boolean'),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'remaining', description: 'Осталось вернуть по оплате', type: 'string'),
            new OA\Property(property: 'decision', type: 'string', enum: ['reverse', 'keep', 'exclude'], nullable: true),
            new OA\Property(property: 'can_review', description: 'Доступна страница решения по ОПиУ', type: 'boolean'),
            new OA\Property(property: 'can_unlink', type: 'boolean'),
        ], type: 'object')),
        new OA\Property(property: 'candidates', description: 'Оплаты, которым эта операция подходит как возврат', type: 'array', items: new OA\Items(required: ['id', 'occurred_at', 'amount', 'available', 'account', 'category', 'description', 'version'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'available', description: 'Сумма, ещё не закрытая возвратами', type: 'string'),
            new OA\Property(property: 'account', type: 'string'),
            new OA\Property(property: 'category', type: 'string', nullable: true),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'version', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'has_more', type: 'boolean'),
    ],
)]
final readonly class CashTransactionRefundsResponse
{
    /** @param array{showRefunds: bool, canLink: bool, refundLinks: list<Link>, candidates: list<Candidate>, refundPage: int, moreRefunds: bool} $section */
    public static function fromSection(CashTransaction $tx, array $section): self
    {
        $id = (string) $tx->getId();

        return new self([
            'visible' => $section['showRefunds'],
            'can_link' => $section['canLink'],
            'amount' => $tx->getAmount(),
            'currency' => $tx->getCurrency(),
            'links' => array_map(static fn (array $link): array => [
                'original_id' => $link['original_id'],
                'refund_id' => $link['refund_id'],
                'is_original' => $link['original_id'] === $id,
                'occurred_at' => $link['day'],
                'amount' => $link['original_id'] === $id ? $link['amount'] : $link['original_amount'],
                'remaining' => $link['remaining'],
                'decision' => $link['decision'],
                'can_review' => !$link['locked'],
                'can_unlink' => $section['canLink'] && !$link['locked'] && !$link['protected'],
            ], $section['refundLinks']),
            'candidates' => array_map(static fn (array $candidate): array => [
                'id' => $candidate['id'],
                'occurred_at' => $candidate['day'],
                'amount' => $candidate['amount'],
                'available' => $candidate['available'],
                'account' => $candidate['account'],
                'category' => $candidate['category'],
                'description' => $candidate['description'],
                'version' => $candidate['version'],
            ], $section['candidates']),
            'page' => $section['refundPage'],
            'has_more' => $section['moreRefunds'],
        ]);
    }

    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }
}
