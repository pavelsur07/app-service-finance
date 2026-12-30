<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CashFileImportPreviewRequest
{
    public const array ACTIONS = ['create', 'unchanged', 'update_description', 'conflict', 'invalid'];

    public function __construct(
        #[Assert\Choice(choices: ['', ...self::ACTIONS])]
        public string $filter = '',
        #[Assert\Range(min: 1, max: 1_000_000)]
        public int $page = 1,
    ) {
    }
}
