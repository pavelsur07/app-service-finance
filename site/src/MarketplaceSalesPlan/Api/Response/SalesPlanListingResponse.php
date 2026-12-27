<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageRow;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Боковая панель «План»: месяц листинга целиком, его дни с планом и фактом, месяцы-основы. */
#[OA\Schema(
    schema: 'SalesPlanListingResponse',
    required: ['month', 'month_label', 'row', 'days', 'bases'],
    properties: [
        new OA\Property(property: 'month', type: 'string', example: '2026-12'),
        new OA\Property(property: 'month_label', type: 'string', example: 'декабрь 2026'),
        new OA\Property(property: 'row', ref: new Model(type: SalesPlanRowResponse::class)),
        new OA\Property(property: 'days', type: 'array', items: new OA\Items(ref: new Model(type: SalesPlanFactRowResponse::class))),
        new OA\Property(property: 'bases', description: 'Месяцы для «Подставить», новые первыми', type: 'array', items: new OA\Items(required: ['month', 'label'], properties: [
            new OA\Property(property: 'month', type: 'string', example: '2026-11'),
            new OA\Property(property: 'label', type: 'string', example: 'ноябрь 2026'),
        ], type: 'object')),
    ],
)]
final readonly class SalesPlanListingResponse
{
    /**
     * @param list<SalesPlanFactRow> $days
     * @param array<string, string> $bases ГГГГ-ММ → подпись
     */
    public function __construct(
        private SalesPlanPageFilter $filter,
        private SalesPlanPageRow $row,
        private array $days,
        private array $bases,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $bases = [];
        foreach ($this->bases as $month => $label) {
            $bases[] = ['month' => $month, 'label' => $label];
        }

        return [
            'month' => $this->filter->month,
            'month_label' => $this->filter->monthLabel(),
            'row' => (new SalesPlanRowResponse($this->row))->toArray(),
            'days' => array_map(static fn (SalesPlanFactRow $day): array => (new SalesPlanFactRowResponse($day))->toArray(), $this->days),
            'bases' => $bases,
        ];
    }
}
