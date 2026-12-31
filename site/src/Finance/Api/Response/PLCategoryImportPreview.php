<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['fileName', 'payload', 'keep', 'keepError', 'update', 'updateError'])]
final readonly class PLCategoryImportPreview
{
    /**
     * @param string|null $payload содержимое файла: возвращается при применении; у компании и шаблона null
     * @param PLCategoryImportPlan|null $keep «только добавить»; null — так импортировать нельзя
     * @param PLCategoryImportPlan|null $update «добавить и обновить»; у шаблона всегда null: существующие статьи он не меняет
     */
    public function __construct(
        public ?string $fileName,
        public ?string $payload,
        public ?PLCategoryImportPlan $keep,
        public ?string $keepError,
        public ?PLCategoryImportPlan $update,
        public ?string $updateError,
    ) {
    }
}
