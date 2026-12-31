<?php

declare(strict_types=1);

namespace App\Finance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Применение показанного предпросмотра. */
#[OA\Schema(required: ['source'])]
final readonly class PLCategoryImportApplyRequest
{
    /**
     * @param string|null $sourceCompanyId для company
     * @param string|null $payload для file: содержимое из предпросмотра
     * @param bool $updateExisting перезаписать совпавшие статьи; шаблон их не меняет
     * @param string|null $fingerprint отпечаток выбранного режима; для file и company обязателен
     */
    public function __construct(
        #[OA\Property(type: 'string', enum: ['company', 'file', 'template'])]
        #[Assert\Choice(choices: ['company', 'file', 'template'], message: 'Выберите источник.')]
        public string $source,
        public ?string $sourceCompanyId = null,
        public ?string $payload = null,
        public bool $updateExisting = false,
        public ?string $fingerprint = null,
    ) {
    }
}
