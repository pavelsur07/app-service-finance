<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use OpenApi\Attributes as OA;
use Pagerfanta\Pagerfanta;

/** Страница операций отчёта качества (50 на страницу, новые сверху). */
#[OA\Schema(
    schema: 'CashAutoRuleOperationsPage',
    required: ['items', 'total', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['id', 'occurred_at', 'description', 'amount', 'currency'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'amount', description: 'Как в БД, без знака', type: 'string'),
            new OA\Property(property: 'currency', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class CashAutoRuleOperationsPage
{
    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    /** @param Pagerfanta<array{id: string, occurred_at: string, description: ?string, amount: string, currency: string}> $pager */
    public static function fromPager(Pagerfanta $pager): self
    {
        $items = [];
        foreach ($pager->getCurrentPageResults() as $row) {
            $items[] = [
                'id' => $row['id'],
                'occurred_at' => substr($row['occurred_at'], 0, 10),
                'description' => $row['description'],
                'amount' => $row['amount'],
                'currency' => $row['currency'],
            ];
        }

        return new self(['items' => $items, 'total' => $pager->getNbResults(), 'page' => $pager->getCurrentPage(), 'limit' => $pager->getMaxPerPage()]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }
}
