<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Request;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\DTO\SaveSalesPlanDaysCommand;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Дни месяца одного листинга: введённое и показанное до правки (`was*`), текстом. */
final readonly class SaveSalesPlanDaysRequest
{
    /**
     * @param list<array{date: string, qty: string, was: string}> $days
     */
    public function __construct(
        #[Assert\NotBlank]
        public string $month = '',
        public string $qty = '',
        public string $was_qty = '',
        public string $check = '',
        public string $was_check = '',
        public string $cost = '',
        public string $was_cost = '',
        #[OA\Property(type: 'array', items: new OA\Items(required: ['date', 'qty', 'was'], properties: [
            new OA\Property(property: 'date', type: 'string', format: 'date'),
            new OA\Property(property: 'qty', description: 'Пусто или 0 — убрать день', type: 'string'),
            new OA\Property(property: 'was', description: 'Показанное количество до правки', type: 'string'),
        ]))]
        #[Assert\Count(min: 1, max: 31)]
        #[Assert\All([new Assert\NotNull(), new Assert\Type('array'), new Assert\Collection(fields: [
            'date' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Date()],
            'qty' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Length(max: 20)],
            'was' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Length(max: 20)],
        ])])]
        public array $days = [],
    ) {
    }

    public function command(string $companyId, string $listingId, \DateTimeImmutable $today): SaveSalesPlanDaysCommand
    {
        return new SaveSalesPlanDaysCommand(
            $companyId,
            $listingId,
            SalesPlanPageFilter::fromQuery(['month' => $this->month], $today),
            $this->qty,
            $this->was_qty,
            $this->check,
            $this->was_check,
            $this->cost,
            $this->was_cost,
            $this->days,
        );
    }
}
