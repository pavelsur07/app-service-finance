<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CashflowGroupCodeRequest
{
    public function __construct(
        #[Assert\Regex(pattern: '/^[A-Za-z0-9_-]{1,64}$/D', message: 'Выберите статью эталона.')]
        #[Assert\NotBlank(message: 'Выберите статью эталона.')]
        public string $code,
    ) {
    }
}
