<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['date', 'target', 'reason', 'lines', 'requestKey', 'journalVersion', 'post'])]
final readonly class TargetRequest
{
    /** @param list<TargetLine> $lines */
    public function __construct(
        #[Assert\Date, Assert\NotBlank] public string $date,
        #[Assert\Regex('/^-?[0-9]+$/D'), Assert\NotBlank] public string $target,
        public string $reason,
        #[Assert\Valid, Assert\Count(min: 1)] public array $lines,
        #[Assert\NotBlank] public string $requestKey,
        public int $journalVersion,
        public bool $post,
        public ?string $documentId = null,
        public ?int $documentVersion = null,
    ) {
    }
}
