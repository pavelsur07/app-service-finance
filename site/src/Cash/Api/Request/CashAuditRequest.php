<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CashAuditRequest
{
    public function __construct(
        #[Assert\Range(min: 1, max: 1_000_000)]
        public int $page = 1,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Date]
        public ?string $from = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Date]
        #[Assert\GreaterThanOrEqual(propertyPath: 'from')]
        public ?string $to = null,
        #[Assert\Choice(['CREATE', 'UPDATE', 'SOFT_DELETE', 'DELETE', 'RESTORE'])]
        public ?string $action = null,
        #[Assert\AtLeastOneOf([new Assert\Uuid(strict: false), new Assert\IdenticalTo('system')])]
        public ?string $actor = null,
        #[Assert\Length(max: 200)]
        public ?string $q = null,
        #[Assert\Uuid]
        public ?string $transaction = null,
    ) {
    }
}
