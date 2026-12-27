<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class FinancialsRequest
{
    public function __construct(
        #[Assert\Date, Assert\NotBlank(allowNull: true)] public ?string $asOf = null,
        #[Assert\Date, Assert\NotBlank(allowNull: true)] public ?string $from = null,
        #[Assert\Length(max: 120)] public string $q = '',
        #[Assert\Choice(['', 'paid', 'unpaid', 'partial', 'debt', 'overdue', 'advance', 'loss', 'overrun', 'missing', 'posted', 'review'])] public string $filter = '',
        #[Assert\Uuid, Assert\NotBlank(allowNull: true)] public ?string $party = null,
        #[Assert\Uuid, Assert\NotBlank(allowNull: true)] public ?string $manager = null,
        #[Assert\Uuid, Assert\NotBlank(allowNull: true)] public ?string $project = null,
        #[Assert\Range(min: 1, max: 1000000)] public int $page = 1,
        #[Assert\Range(min: 1, max: 200)] public int $limit = 20,
        #[Assert\Choice(['', '0', '5', '7', '10', '18', '20', '22', 'exempt', 'unknown'])] public string $rate = '',
        #[Assert\Choice(['', 'deal', 'customer', 'manager', 'project', 'center'])] public string $groupBy = '',
        #[Assert\AtLeastOneOf([new Assert\IdenticalTo('none'), new Assert\Uuid()])] public ?string $bucket = null,
    ) {
    }
}
